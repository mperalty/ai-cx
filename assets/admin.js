/**
 * AI Context Registry - Admin Scripts
 *
 * Handles:
 * - Bulk delete confirmation on library page
 * - Live token estimation on add/edit form
 * - Delete confirmation on edit form
 */
( function () {
	'use strict';

	document.addEventListener( 'DOMContentLoaded', function () {
		initBulkDeleteConfirmation();
		initTokenEstimation();
		initDeleteConfirmation();
	} );

	/**
	 * Confirm bulk delete actions on the library list table.
	 */
	function initBulkDeleteConfirmation() {
		var form = document.querySelector( '.wrap form' );
		if ( ! form || document.getElementById( 'aicx-item-form' ) ) {
			return;
		}

		form.addEventListener( 'submit', function ( e ) {
			var action = '';
			var topSelect = form.querySelector( 'select[name="action"]' );
			var bottomSelect = form.querySelector( 'select[name="action2"]' );

			if ( topSelect && topSelect.value !== '-1' ) {
				action = topSelect.value;
			} else if ( bottomSelect && bottomSelect.value !== '-1' ) {
				action = bottomSelect.value;
			}

			if ( 'bulk_delete' === action ) {
				var checked = form.querySelectorAll( 'input[name="item_ids[]"]:checked' );
				if ( checked.length > 0 && ! confirmDelete( checked.length ) ) {
					e.preventDefault();
				}
			}
		} );
	}

	/**
	 * Live token estimation for content textareas.
	 *
	 * Uses the same heuristic as Repository::estimate_tokens():
	 * ceil( word_count * 1.35 )
	 */
	function initTokenEstimation() {
		var textareas = document.querySelectorAll( '.aicx-token-source' );

		if ( ! textareas.length ) {
			return;
		}

		textareas.forEach( function ( textarea ) {
			textarea.addEventListener( 'input', debounce( function () {
				updateTokenEstimate( textarea );
			}, 200 ) );
		} );
	}

	/**
	 * Update the token estimate display for a textarea.
	 *
	 * @param {HTMLTextAreaElement} textarea The content textarea.
	 */
	function updateTokenEstimate( textarea ) {
		var content = textarea.value.trim();
		var tokens = estimateTokens( content );
		var formatted = tokens.toLocaleString();

		// Map textarea ID to field key: content_raw -> raw, content_summary -> summary, etc.
		var fieldKey = textarea.id.replace( 'content_', '' );

		// Update inline count below the textarea.
		var inlineCount = textarea.parentNode.querySelector( '.aicx-token-value' );
		if ( inlineCount ) {
			inlineCount.textContent = formatted;
		}

		// Update sidebar token table.
		var sidebarCell = document.querySelector( '.aicx-token-sidebar-value[data-field="' + fieldKey + '"]' );
		if ( sidebarCell ) {
			sidebarCell.textContent = formatted;
		}
	}

	/**
	 * Estimate tokens from text content.
	 *
	 * Mirrors Repository::estimate_tokens(): ceil( word_count * 1.35 )
	 *
	 * @param {string} content The text content.
	 * @return {number} Estimated token count.
	 */
	function estimateTokens( content ) {
		if ( ! content ) {
			return 0;
		}

		var words = content.split( /\s+/ ).filter( function ( w ) {
			return w.length > 0;
		} );

		return Math.ceil( words.length * 1.35 );
	}

	/**
	 * Confirm permanent delete on the edit form.
	 */
	function initDeleteConfirmation() {
		var deleteForm = document.querySelector( '.aicx-delete-form' );

		if ( ! deleteForm ) {
			return;
		}

		deleteForm.addEventListener( 'submit', function ( e ) {
			if ( ! confirmDelete( 1 ) ) {
				e.preventDefault();
			}
		} );
	}

	/**
	 * Show a delete confirmation dialog.
	 *
	 * @param {number} count Number of items to delete.
	 * @return {boolean} True if confirmed.
	 */
	function confirmDelete( count ) {
		var message = count === 1
			? 'Are you sure you want to permanently delete this item? This cannot be undone.'
			: 'Are you sure you want to permanently delete ' + count + ' items? This cannot be undone.';

		/* eslint-disable no-alert */
		return window.confirm( message );
		/* eslint-enable no-alert */
	}

	/**
	 * Simple debounce helper.
	 *
	 * @param {Function} fn  The function to debounce.
	 * @param {number}   ms  Delay in milliseconds.
	 * @return {Function} Debounced function.
	 */
	function debounce( fn, ms ) {
		var timer;
		return function () {
			clearTimeout( timer );
			timer = setTimeout( fn, ms );
		};
	}
} )();
