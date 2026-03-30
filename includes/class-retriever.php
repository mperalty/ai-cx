<?php

namespace AICX;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Filter, score, and budget-fit context retrieval.
 *
 * Three-phase pipeline:
 *   1. Hard filters  — status, duplicates, sensitivity, facets, candidate cap
 *   2. Scoring       — deterministic weighted formula
 *   3. Budget fitting — walk ranked candidates under token_budget and max_items
 */
class Retriever {

	private \wpdb $db;
	private Repository $repository;

	/** Maximum candidates to score after hard filters. */
	private const CANDIDATE_CAP = 200;

	/** Valid content_depth values. */
	private const VALID_DEPTHS = [ 'compact', 'summary', 'raw', 'adaptive' ];

	/**
	 * Priority threshold for "essential" items.
	 *
	 * Items with manual_priority >= this value are reserved into the budget
	 * first, before normal scored items are fitted. This guarantees that
	 * brand voice, style guides, and other must-have context always appears.
	 *
	 * Third-party plugins can mark items as essential by setting
	 * manual_priority to 10 when registering or upserting context.
	 */
	private const ESSENTIAL_PRIORITY_THRESHOLD = 10;

	/**
	 * @param \wpdb      $db         WordPress database object.
	 * @param Repository $repository Repository instance for table names and helpers.
	 */
	public function __construct( \wpdb $db, Repository $repository ) {
		$this->db         = $db;
		$this->repository = $repository;
	}

	/**
	 * Retrieve ranked context items within a token budget.
	 *
	 * @param array $args {
	 *     @type string   $task_type     Task type filter.
	 *     @type string[] $domains       Domain facet filters.
	 *     @type string[] $audiences     Audience facet filters.
	 *     @type string   $query         Free-text search term.
	 *     @type int      $max_items     Maximum number of items to return.
	 *     @type int      $token_budget  Token budget ceiling.
	 *     @type string   $content_depth One of 'compact', 'summary', 'raw', 'adaptive'.
	 * }
	 * @return array {
	 *     @type array $items            Ranked context items.
	 *     @type int   $remaining_budget Remaining token budget after fitting.
	 * }
	 */
	public function retrieve( array $args = [] ): array {
		$args = $this->normalize_args( $args );

		// Phase 0: Resolve caller access level.
		$access_level = $this->resolve_access_level();

		// Phase 1: Hard filters — build candidate set.
		$candidates = $this->filter_candidates( $args, $access_level );

		if ( empty( $candidates ) ) {
			return [
				'items'            => [],
				'remaining_budget' => $args['token_budget'],
			];
		}

		// Phase 1.5: Extract keywords from the free-text query.
		$keywords = $this->extract_keywords( $args['query'] );

		// Phase 2: Deterministic scoring.
		$scored = $this->score_candidates( $candidates, $args, $keywords );

		// Phase 2.5: Separate essential items (priority >= threshold).
		// Essential items are reserved into the budget first, guaranteeing
		// they appear in results regardless of score ranking.
		[ $essential, $normal ] = $this->partition_essential( $scored );

		// Phase 3: Budget fitting — essential first, then normal.
		return $this->fit_with_essential( $essential, $normal, $args );
	}

	// =========================================================================
	// Argument normalization.
	// =========================================================================

	/**
	 * Normalize and apply defaults to retrieval arguments.
	 */
	private function normalize_args( array $args ): array {
		$args['task_type']     = sanitize_text_field( $args['task_type'] ?? '' );
		$args['domains']       = isset( $args['domains'] ) && is_array( $args['domains'] ) ? $args['domains'] : [];
		$args['audiences']     = isset( $args['audiences'] ) && is_array( $args['audiences'] ) ? $args['audiences'] : [];
		$args['query']         = sanitize_text_field( $args['query'] ?? '' );
		$args['max_items']     = max( 1, (int) ( $args['max_items'] ?? 5 ) );
		$args['token_budget']  = max( 1, (int) ( $args['token_budget'] ?? 800 ) );
		$args['content_depth'] = in_array( $args['content_depth'] ?? '', self::VALID_DEPTHS, true )
			? $args['content_depth']
			: 'adaptive';

		// Normalize facet values to slug form.
		$args['domains']   = $this->repository->normalize_facet_values( $args['domains'] );
		$args['audiences'] = $this->repository->normalize_facet_values( $args['audiences'] );

		if ( '' !== $args['task_type'] ) {
			$normalized = $this->repository->normalize_facet_values( [ $args['task_type'] ] );
			$args['task_type'] = $normalized[0] ?? '';
		}

		return $args;
	}

	// =========================================================================
	// T-4.2: Access Resolution.
	// =========================================================================

	/**
	 * Resolve the caller's maximum sensitivity access level.
	 *
	 * In PHP contexts with a current user, capabilities gate access:
	 *   - read_ai_context_restricted → restricted (sees all)
	 *   - read_ai_context_internal   → internal (sees public + internal)
	 *   - otherwise                  → public only
	 *
	 * In trusted internal plugin calls without a user context,
	 * default to internal access. Restricted requires explicit handling.
	 *
	 * @return string 'public', 'internal', or 'restricted'
	 */
	private function resolve_access_level(): string {
		$user_id = get_current_user_id();

		if ( 0 === $user_id ) {
			// No user context — trusted internal call, default to internal.
			return 'internal';
		}

		if ( current_user_can( 'read_ai_context_restricted' ) ) {
			return 'restricted';
		}

		if ( current_user_can( 'read_ai_context_internal' ) ) {
			return 'internal';
		}

		return 'public';
	}

	// =========================================================================
	// T-4.3: Phase 1 — Hard Filters.
	// =========================================================================

	/**
	 * Build and execute the hard-filter query to produce the candidate set.
	 *
	 * Rules:
	 *   - Only status = active
	 *   - Exclude duplicate_of_id IS NOT NULL
	 *   - Filter sensitivity based on resolved access level
	 *   - Exclude stale time_sensitive items past review_after_gmt
	 *   - Filter by facets through aicx_item_facets joins
	 *   - Cap to CANDIDATE_CAP
	 *
	 * @return array[] Array of candidate row arrays (with facets loaded).
	 */
	private function filter_candidates( array $args, string $access_level ): array {
		$items_table  = $this->repository->items_table();
		$facets_table = $this->repository->facets_table();

		$wheres = [];
		$joins  = '';

		// Only active items.
		$wheres[] = "i.status = 'active'";

		// Exclude known duplicates.
		$wheres[] = 'i.duplicate_of_id IS NULL';

		// Sensitivity filter based on access level.
		$allowed_sensitivities = $this->get_allowed_sensitivities( $access_level );
		$placeholders          = implode( ', ', array_fill( 0, count( $allowed_sensitivities ), '%s' ) );
		$wheres[]              = $this->db->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			"i.sensitivity IN ($placeholders)",
			...$allowed_sensitivities
		);

		// Exclude obviously stale time_sensitive content past its review date.
		$now      = gmdate( 'Y-m-d H:i:s' );
		$wheres[] = $this->db->prepare(
			"NOT (i.freshness_class = 'time_sensitive' AND i.review_after_gmt IS NOT NULL AND i.review_after_gmt < %s)",
			$now
		);

		// Facet filters through joins.
		$facet_filters = [
			'task_type' => '' !== $args['task_type'] ? [ $args['task_type'] ] : [],
			'domain'    => $args['domains'],
			'audience'  => $args['audiences'],
		];

		foreach ( $facet_filters as $facet_type => $values ) {
			if ( empty( $values ) ) {
				continue;
			}

			$alias        = 'f_' . $facet_type;
			$ph           = implode( ', ', array_fill( 0, count( $values ), '%s' ) );
			$in_clause    = $this->db->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$ph,
				...$values
			);

			$joins .= " INNER JOIN {$facets_table} {$alias}"
				. " ON i.id = {$alias}.item_id"
				. ' AND ' . $this->db->prepare( "{$alias}.facet_type = %s", $facet_type )
				. " AND {$alias}.facet_value IN ({$in_clause})";
		}

		$where_clause = ' WHERE ' . implode( ' AND ', $wheres );

		// Order by manual_priority DESC, usefulness_score DESC to get the best candidates first.
		$sql = "SELECT DISTINCT i.* FROM {$items_table} i"
			. $joins
			. $where_clause
			. ' ORDER BY i.manual_priority DESC, i.usefulness_score DESC, i.id ASC'
			. $this->db->prepare( ' LIMIT %d', self::CANDIDATE_CAP );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $this->db->get_results( $sql );

		if ( empty( $rows ) ) {
			return [];
		}

		$item_ids  = array_map( static fn( object $row ): int => (int) $row->id, $rows );
		$facet_map = $this->repository->get_facets_for_items( $item_ids );

		return array_map(
			fn( object $row ): array => $this->hydrate_candidate(
				$row,
				$facet_map[ (int) $row->id ] ?? []
			),
			$rows
		);
	}

	/**
	 * Map access level to allowed sensitivity values.
	 *
	 * @return string[]
	 */
	private function get_allowed_sensitivities( string $access_level ): array {
		return match ( $access_level ) {
			'restricted' => [ 'public', 'internal', 'restricted' ],
			'internal'   => [ 'public', 'internal' ],
			default      => [ 'public' ],
		};
	}

	/**
	 * Hydrate a raw DB row into an array with facets.
	 */
	private function hydrate_candidate( object $row, array $facets ): array {
		$item = (array) $row;

		// Cast numeric fields.
		$item['id']                      = (int) $item['id'];
		$item['manual_priority']         = (int) $item['manual_priority'];
		$item['usefulness_score']        = (float) $item['usefulness_score'];
		$item['usage_count']             = (int) $item['usage_count'];
		$item['positive_feedback_count'] = (int) $item['positive_feedback_count'];
		$item['negative_feedback_count'] = (int) $item['negative_feedback_count'];
		$item['token_estimate_raw']      = (int) $item['token_estimate_raw'];
		$item['token_estimate_summary']  = (int) $item['token_estimate_summary'];
		$item['token_estimate_compact']  = (int) $item['token_estimate_compact'];
		$item['duplicate_of_id']         = isset( $item['duplicate_of_id'] ) ? (int) $item['duplicate_of_id'] : null;

		$item['task_types'] = $facets['task_type'] ?? [];
		$item['domains']    = $facets['domain'] ?? [];
		$item['audiences']  = $facets['audience'] ?? [];

		return $item;
	}

	// =========================================================================
	// T-4.4: Keyword Extraction.
	// =========================================================================

	/**
	 * Extract normalized keywords from a free-text query.
	 *
	 * - Converts to lowercase
	 * - Splits on non-alphanumeric boundaries
	 * - Ignores words shorter than 4 characters
	 * - De-duplicates
	 *
	 * @return string[]
	 */
	private function extract_keywords( string $query ): array {
		if ( '' === $query ) {
			return [];
		}

		$query = strtolower( $query );
		$words = preg_split( '/[^a-z0-9]+/', $query, -1, PREG_SPLIT_NO_EMPTY );

		// Filter out short words.
		$words = array_filter( $words, fn( string $w ): bool => strlen( $w ) >= 4 );

		return array_values( array_unique( $words ) );
	}

	// =========================================================================
	// T-4.5 & T-4.6: Phase 2 — Deterministic Scoring.
	// =========================================================================

	/**
	 * Score every candidate using the deterministic formula.
	 *
	 * score =
	 *     (task_match * 25)
	 *   + (domain_overlap * 18)
	 *   + (audience_overlap * 8)
	 *   + (manual_priority * 3)
	 *   + (usefulness_score * 20)
	 *   + (recent_usage_bonus * 5)
	 *   + (keyword_hits * 4)
	 *   - (staleness_penalty * 20)
	 *
	 * @param array[]  $candidates Hydrated candidate arrays.
	 * @param array    $args       Normalized retrieval args.
	 * @param string[] $keywords   Extracted query keywords.
	 * @return array[] Candidates with `_retrieval_score` and `_score_breakdown` attached, sorted.
	 */
	private function score_candidates( array $candidates, array $args, array $keywords ): array {
		$now = time();

		foreach ( $candidates as &$item ) {
			$breakdown = [];

			// Task match: 1 if any of the item's task_types match the requested task_type.
			$task_match = 0;
			if ( '' !== $args['task_type'] && in_array( $args['task_type'], $item['task_types'], true ) ) {
				$task_match = 1;
			}
			$breakdown['task_match'] = $task_match * 25;

			// Domain overlap: count of matching domains.
			$domain_overlap = 0;
			if ( ! empty( $args['domains'] ) ) {
				$domain_overlap = count( array_intersect( $args['domains'], $item['domains'] ) );
			}
			$breakdown['domain_overlap'] = $domain_overlap * 18;

			// Audience overlap: count of matching audiences.
			$audience_overlap = 0;
			if ( ! empty( $args['audiences'] ) ) {
				$audience_overlap = count( array_intersect( $args['audiences'], $item['audiences'] ) );
			}
			$breakdown['audience_overlap'] = $audience_overlap * 8;

			// Manual priority: 1–10 scale.
			$breakdown['manual_priority'] = $item['manual_priority'] * 3;

			// Usefulness score: 0.0–1.0 decimal.
			$breakdown['usefulness_score'] = $item['usefulness_score'] * 20;

			// Recent usage bonus: decays over 30 days from last use.
			$recent_usage_bonus = 0.0;
			if ( ! empty( $item['last_used_gmt'] ) && '0000-00-00 00:00:00' !== $item['last_used_gmt'] ) {
				$last_used_ts = strtotime( $item['last_used_gmt'] );
				if ( false !== $last_used_ts ) {
					$days_ago = ( $now - $last_used_ts ) / 86400;
					if ( $days_ago < 30 ) {
						$recent_usage_bonus = 1.0 - ( $days_ago / 30.0 );
					}
				}
			}
			$breakdown['recent_usage_bonus'] = round( $recent_usage_bonus * 5, 4 );

			// Keyword hits: count of unique keywords found in title + content fields.
			$keyword_hits = 0;
			if ( ! empty( $keywords ) ) {
				$searchable = strtolower(
					$item['title'] . ' '
					. $item['content_compact'] . ' '
					. $item['content_summary']
				);

				foreach ( $keywords as $kw ) {
					if ( str_contains( $searchable, $kw ) ) {
						++$keyword_hits;
					}
				}
			}
			$breakdown['keyword_hits'] = $keyword_hits * 4;

			// Staleness penalty: applies to time_sensitive items past review_after_gmt.
			$staleness_penalty = 0.0;
			if (
				'time_sensitive' === $item['freshness_class']
				&& ! empty( $item['review_after_gmt'] )
				&& '0000-00-00 00:00:00' !== $item['review_after_gmt']
			) {
				$review_ts = strtotime( $item['review_after_gmt'] );
				if ( false !== $review_ts && $now > $review_ts ) {
					// Penalty scales with how far past the review date (capped at 1.0).
					$days_overdue      = ( $now - $review_ts ) / 86400;
					$staleness_penalty = min( 1.0, $days_overdue / 30.0 );
				}
			}
			$breakdown['staleness_penalty'] = round( -$staleness_penalty * 20, 4 );

			// Total score.
			$score = array_sum( $breakdown );
			$item['_retrieval_score'] = round( $score, 4 );
			$item['_score_breakdown'] = $breakdown;
		}
		unset( $item );

		// Sort: score DESC, manual_priority DESC, id ASC.
		usort( $candidates, function ( array $a, array $b ): int {
			if ( $a['_retrieval_score'] !== $b['_retrieval_score'] ) {
				return $b['_retrieval_score'] <=> $a['_retrieval_score'];
			}
			if ( $a['manual_priority'] !== $b['manual_priority'] ) {
				return $b['manual_priority'] <=> $a['manual_priority'];
			}
			return $a['id'] <=> $b['id'];
		} );

		return $candidates;
	}

	// =========================================================================
	// T-4.7 & T-4.8: Phase 3 — Budget Fitting & Response Assembly.
	// =========================================================================

	/**
	 * Partition scored candidates into essential (priority >= threshold) and normal.
	 *
	 * Both lists retain their score-based ordering.
	 *
	 * @param array[] $scored All scored candidates.
	 * @return array{0: array[], 1: array[]} [ essential, normal ]
	 */
	private function partition_essential( array $scored ): array {
		$essential = [];
		$normal    = [];

		foreach ( $scored as $item ) {
			if ( $item['manual_priority'] >= self::ESSENTIAL_PRIORITY_THRESHOLD ) {
				$essential[] = $item;
			} else {
				$normal[] = $item;
			}
		}

		return [ $essential, $normal ];
	}

	/**
	 * Fit essential items into the budget first, then fill remaining space with normal items.
	 *
	 * Essential items are guaranteed to appear (token budget permitting) regardless
	 * of their retrieval score. They consume budget and max_items slots before
	 * normal items are considered.
	 *
	 * @param array[] $essential Essential-priority candidates (already scored/sorted).
	 * @param array[] $normal    Normal-priority candidates (already scored/sorted).
	 * @param array   $args      Normalized retrieval args.
	 * @return array { items: array[], remaining_budget: int }
	 */
	private function fit_with_essential( array $essential, array $normal, array $args ): array {
		if ( empty( $essential ) ) {
			// No essential items — use the standard path with all candidates.
			return $this->fit_to_budget( $normal, $args );
		}

		// Phase 3a: Reserve essential items first.
		$essential_result = $this->fit_to_budget( $essential, $args );

		$reserved_items   = $essential_result['items'];
		$remaining_budget = $essential_result['remaining_budget'];
		$remaining_slots  = $args['max_items'] - count( $reserved_items );

		if ( $remaining_slots <= 0 || $remaining_budget <= 0 ) {
			return $essential_result;
		}

		// Phase 3b: Fill remaining space with normal items.
		$normal_args                 = $args;
		$normal_args['token_budget'] = $remaining_budget;
		$normal_args['max_items']    = $remaining_slots;

		$normal_result = $this->fit_to_budget( $normal, $normal_args );

		return [
			'items'            => array_merge( $reserved_items, $normal_result['items'] ),
			'remaining_budget' => $normal_result['remaining_budget'],
		];
	}

	/**
	 * Walk ranked candidates, respect max_items and token_budget, select content depth.
	 *
	 * @return array { items: array[], remaining_budget: int }
	 */
	private function fit_to_budget( array $scored, array $args ): array {
		$budget    = $args['token_budget'];
		$max_items = $args['max_items'];
		$depth     = $args['content_depth'];
		$result    = [];

		if ( 'adaptive' === $depth ) {
			return $this->fit_adaptive( $scored, $budget, $max_items, $args );
		}

		foreach ( $scored as $item ) {
			if ( count( $result ) >= $max_items ) {
				break;
			}

			$content_result = $this->select_content( $item, $depth );
			$token_cost     = $this->get_token_cost_for_mode( $item, $content_result['mode'] );

			if ( $token_cost > $budget ) {
				// Try a smaller depth if budget is tight.
				$fallback = $this->fallback_content( $item, $depth );
				if ( null !== $fallback ) {
					$token_cost = $this->get_token_cost_for_mode( $item, $fallback['mode'] );
					if ( $token_cost <= $budget ) {
						$content_result = $fallback;
					} else {
						continue;
					}
				} else {
					continue;
				}
			}

			$budget  -= $token_cost;
			$result[] = $this->assemble_item( $item, $content_result, $token_cost );
		}

		return [
			'items'            => $result,
			'remaining_budget' => $budget,
		];
	}

	/**
	 * Adaptive mode: start compact, then upgrade top items to summary if budget remains.
	 */
	private function fit_adaptive( array $scored, int $budget, int $max_items, array $args ): array {
		// Pass 1: Select compact content for all eligible items.
		$selected = [];

		foreach ( $scored as $item ) {
			if ( count( $selected ) >= $max_items ) {
				break;
			}

			$content_result = $this->select_content( $item, 'compact' );
			$token_cost     = $this->get_token_cost_for_mode( $item, $content_result['mode'] );

			if ( $token_cost > $budget ) {
				continue;
			}

			$budget    -= $token_cost;
			$selected[] = [
				'item'       => $item,
				'content'    => $content_result['content'],
				'mode'       => $content_result['mode'],
				'token_cost' => $token_cost,
			];
		}

		// Pass 2: Upgrade top items to summary if budget remains.
		// Never emit raw in adaptive mode.
		foreach ( $selected as $idx => &$entry ) {
			if ( 'summary' === $entry['mode'] || 'raw' === $entry['mode'] ) {
				continue;
			}

			if ( '' === trim( $entry['item']['content_summary'] ) ) {
				continue;
			}

			$summary_content = [
				'content' => $entry['item']['content_summary'],
				'mode'    => 'summary',
			];
			$summary_tokens = $this->get_token_cost_for_mode( $entry['item'], 'summary' );
			$delta          = $summary_tokens - $entry['token_cost'];

			if ( $delta <= $budget ) {
				$budget              -= $delta;
				$entry['content']     = $summary_content['content'];
				$entry['mode']        = $summary_content['mode'];
				$entry['token_cost']  = $summary_tokens;
			}
		}
		unset( $entry );

		// Assemble response.
		$items = [];
		foreach ( $selected as $entry ) {
			$items[] = $this->assemble_item(
				$entry['item'],
				[ 'content' => $entry['content'], 'mode' => $entry['mode'] ],
				$entry['token_cost']
			);
		}

		return [
			'items'            => $items,
			'remaining_budget' => $budget,
		];
	}

	/**
	 * Select content at the requested depth, falling back if the field is empty.
	 *
	 * Fallback chains:
	 *   summary → compact → raw
	 *   compact → summary → raw
	 *   raw     → summary → compact
	 *
	 * @return array{ content: string, mode: string }
	 */
	private function select_content( array $item, string $depth ): array {
		$fields = [
			'compact' => $item['content_compact'],
			'summary' => $item['content_summary'],
			'raw'     => $item['content_raw'],
		];

		// Fallback chains.
		$chains = [
			'compact' => [ 'compact', 'summary', 'raw' ],
			'summary' => [ 'summary', 'compact', 'raw' ],
			'raw'     => [ 'raw', 'summary', 'compact' ],
		];

		$chain = $chains[ $depth ] ?? $chains['compact'];

		foreach ( $chain as $mode ) {
			if ( '' !== trim( $fields[ $mode ] ?? '' ) ) {
				return [
					'content' => $fields[ $mode ],
					'mode'    => $mode,
				];
			}
		}

		// Absolute fallback — should not happen for valid items.
		return [
			'content' => $item['content_raw'],
			'mode'    => 'raw',
		];
	}

	/**
	 * Attempt a fallback to a smaller content depth.
	 *
	 * @return array{ content: string, mode: string }|null Null if no smaller fallback available.
	 */
	private function fallback_content( array $item, string $original_depth ): ?array {
		// Fallback order for budget overflow: try progressively smaller depths.
		$fallback_order = [
			'raw'     => [ 'summary', 'compact' ],
			'summary' => [ 'compact' ],
			'compact' => [],
		];

		$fallbacks = $fallback_order[ $original_depth ] ?? [];

		foreach ( $fallbacks as $mode ) {
			$result = $this->select_content( $item, $mode );
			if ( '' !== trim( $result['content'] ) ) {
				return $result;
			}
		}

		return null;
	}

	/**
	 * Get the token cost for a selected content mode.
	 *
	 * Uses the precomputed token-estimate columns from persistence. A defensive
	 * runtime estimate is only used when the stored estimate is unexpectedly 0
	 * for non-empty content.
	 */
	private function get_token_cost_for_mode( array $item, string $mode ): int {
		$field_map = [
			'compact' => 'token_estimate_compact',
			'summary' => 'token_estimate_summary',
			'raw'     => 'token_estimate_raw',
		];

		$token_field = $field_map[ $mode ] ?? 'token_estimate_raw';
		$token_cost  = (int) ( $item[ $token_field ] ?? 0 );

		if ( $token_cost > 0 ) {
			return $token_cost;
		}

		$content_map = [
			'compact' => $item['content_compact'],
			'summary' => $item['content_summary'],
			'raw'     => $item['content_raw'],
		];
		$content = $content_map[ $mode ] ?? '';

		return '' === trim( $content ) ? 0 : $this->repository->estimate_tokens( $content );
	}

	/**
	 * Assemble a single item into the documented response shape.
	 */
	private function assemble_item( array $item, array $content_result, int $token_cost ): array {
		return [
			'id'               => $item['id'],
			'title'            => $item['title'],
			'content'          => $content_result['content'],
			'mode'             => $content_result['mode'],
			'source_type'      => $item['source_type'],
			'source_ref'       => $item['source_ref'],
			'task_types'       => $item['task_types'],
			'domains'          => $item['domains'],
			'audiences'        => $item['audiences'],
			'usefulness_score' => $item['usefulness_score'],
			'retrieval_score'  => $item['_retrieval_score'],
			'token_cost'       => $token_cost,
		];
	}
}
