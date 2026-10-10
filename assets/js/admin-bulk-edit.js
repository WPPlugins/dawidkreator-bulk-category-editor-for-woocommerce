/* global wbceBulkEditL10n */
( function ( $ ) {
	'use strict';

	var l10n = wbceBulkEditL10n;
	var fieldsLoaded = false;
	var fieldsLoading = false;
	var nativeSubmitting = false;
	var nativeDirty = false;
	var running = false;
	var runSettled = false;
	var cancelRequested = false;
	var batchRequest = null;
	var runId = '';
	var runUpdated = 0;
	var runTotal = 0;
	var runHadSuccess = false;
	var $modal = null;
	var pendingRun = null;
	var batchTimeout = 60000;

	function selectedProductIds() {
		return $( '#the-list input[name="post[]"]:checked' )
			.map( function () {
				return parseInt( this.value, 10 );
			} )
			.get()
			.filter( function ( id ) {
				return id > 0;
			} );
	}

	function currentAction() {
		return $( '#bulk-edit input[name="wbce_cat_action"]:checked' ).val() || '';
	}

	function nativeCategoryInputs() {
		return $( '#bulk-edit' ).find( 'input[name="tax_input[product_cat][]"]' );
	}

	function resetBulkCategoryAction() {
		$( '#bulk-edit input[name="wbce_cat_action"][value=""]' ).prop( 'checked', true );
	}

	function resetCategoryInputs() {
		$( '#bulk-edit input[name="wbce_cat_ids[]"]' ).prop( 'checked', false );
		$( '#bulk-edit select[name="wbce_replace_from"], #bulk-edit select[name="wbce_replace_to"]' ).val( '0' );
	}

	function repositionWbcePanel() {
		var $panel = $( '#wbce-bulk-categories-panel' );
		var $wrapper = $( '#bulk-edit .inline-edit-wrapper' );

		if ( ! $panel.length || ! $wrapper.length ) {
			return;
		}

		if ( $panel.parent()[ 0 ] !== $wrapper[ 0 ] || $panel.prev().length ) {
			$wrapper.prepend( $panel );
		}
	}

	function toggleNativeProductCategories( disable ) {
		nativeCategoryInputs().prop( 'disabled', disable );
	}

	function loadCategoryFields() {
		if ( fieldsLoaded || fieldsLoading ) {
			return;
		}

		fieldsLoading = true;

		var $checklistWrap = $( '#bulk-edit .wbce-category-checklist' );
		var $replaceWrap = $( '#bulk-edit .wbce-replace-fields' );

		$checklistWrap.empty().append( $( '<p class="wbce-loading-text"></p>' ).text( l10n.loading ) );
		$replaceWrap.empty().append( $( '<p class="wbce-loading-text"></p>' ).text( l10n.loading ) );

		$.post( l10n.ajaxUrl, {
			action: 'wbce_load_category_fields',
			nonce: l10n.nonce,
		} )
			.done( function ( response ) {
				if ( ! response || ! response.success || ! response.data ) {
					window.alert( l10n.loadError );
					return;
				}
				$checklistWrap.html( response.data.checklist ).attr( 'data-wbce-loaded', '1' );
				$replaceWrap.html( response.data.replace ).attr( 'data-wbce-loaded', '1' );
				fieldsLoaded = true;
			} )
			.fail( function () {
				window.alert( l10n.loadError );
			} )
			.always( function () {
				fieldsLoading = false;
			} );
	}

	function toggleCategoryFields() {
		var $bulk = $( '#bulk-edit' );
		if ( ! $bulk.length ) {
			return;
		}

		var action = currentAction();

		$bulk.find( '.wbce-fields-add-remove' ).prop( 'hidden', action !== 'add' && action !== 'remove' );
		$bulk.find( '.wbce-fields-replace' ).prop( 'hidden', action !== 'replace' );
		$bulk.find( '.wbce-remove-hint' ).prop( 'hidden', action !== 'remove' );
		$bulk.find( '.wbce-hint-add' ).prop( 'hidden', action !== 'add' );
		$bulk.find( '.wbce-hint-remove' ).prop( 'hidden', action !== 'remove' );
		$bulk.find( '.wbce-hint-replace' ).prop( 'hidden', action !== 'replace' );

		toggleNativeProductCategories( !! action );

		if ( action ) {
			loadCategoryFields();
		}
	}

	function formatMessage( template, replacements ) {
		var message = template;
		$.each( replacements, function ( key, value ) {
			message = message.split( key ).join( String( value ) );
		} );
		return message;
	}

	function collectOperation( action ) {
		var $bulk = $( '#bulk-edit' );

		if ( action === 'replace' ) {
			var $from = $bulk.find( 'select[name="wbce_replace_from"]' );
			var $to = $bulk.find( 'select[name="wbce_replace_to"]' );
			var fromVal = $from.val();
			var toVal = $to.val();

			if ( ! fromVal || fromVal === '0' || ! toVal || toVal === '0' || fromVal === toVal ) {
				window.alert( l10n.missingReplace );
				return null;
			}

			return {
				action: action,
				catIds: [],
				labels: '',
				from: fromVal,
				to: toVal,
				fromText: $from.find( 'option:selected' ).text().trim(),
				toText: $to.find( 'option:selected' ).text().trim(),
			};
		}

		var ids = [];
		var labels = [];
		$bulk.find( 'input[name="wbce_cat_ids[]"]:checked' ).each( function () {
			ids.push( this.value );
			var label = $( this ).closest( 'label' ).text().trim();
			if ( label ) {
				labels.push( label );
			}
		} );

		if ( ! ids.length ) {
			window.alert( l10n.missingCategories );
			return null;
		}

		return {
			action: action,
			catIds: ids,
			labels: labels.join( ', ' ),
			from: '0',
			to: '0',
		};
	}

	function confirmMessage( op, count ) {
		var single = count === 1;

		if ( op.action === 'replace' ) {
			return formatMessage( single ? l10n.confirmReplaceSingle : l10n.confirmReplace, {
				'%1$s': op.fromText,
				'%2$s': op.toText,
				'%3$d': count,
			} );
		}

		var template = op.action === 'remove'
			? ( single ? l10n.confirmRemoveSingle : l10n.confirmRemove )
			: ( single ? l10n.confirmAddSingle : l10n.confirmAdd );

		return formatMessage( template, { '%1$s': op.labels, '%2$d': count } );
	}

	function getModal() {
		if ( $modal ) {
			return $modal;
		}

		$modal = $(
			'<div class="wbce-modal" hidden>' +
				'<div class="wbce-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="wbce-modal-title">' +
					'<h2 id="wbce-modal-title" class="wbce-modal__title"></h2>' +
					'<p class="wbce-modal__message"></p>' +
					'<p class="wbce-modal__dont-show"><label><input type="checkbox" class="wbce-modal__dont-show-input" /> <span></span></label></p>' +
					'<div class="wbce-modal__progress" hidden>' +
						'<progress class="wbce-modal__bar" max="1" value="0"></progress>' +
						'<p class="wbce-modal__status" aria-live="polite"></p>' +
					'</div>' +
					'<div class="wbce-modal__buttons">' +
						'<button type="button" class="button wbce-modal__cancel"></button>' +
						'<button type="button" class="button button-primary wbce-modal__save"></button>' +
						'<button type="button" class="button button-primary wbce-modal__close" hidden></button>' +
					'</div>' +
				'</div>' +
			'</div>'
		);

		$modal.find( '.wbce-modal__title' ).text( l10n.modalTitle );
		$modal.find( '.wbce-modal__dont-show span' ).text( l10n.dontShowAgain );
		$modal.find( '.wbce-modal__cancel' ).text( l10n.cancel );
		$modal.find( '.wbce-modal__save' ).text( l10n.save );
		$modal.find( '.wbce-modal__close' ).text( l10n.close );

		$modal.on( 'click', '.wbce-modal__cancel', function () {
			if ( running ) {
				requestCancel();
				return;
			}
			closeModal();
		} );
		$modal.on( 'click', '.wbce-modal__save', onModalSave );
		$modal.on( 'click', '.wbce-modal__close', function () {
			if ( $modal.data( 'reloadOnClose' ) ) {
				window.location.reload();
				return;
			}
			closeModal();
		} );
		$modal.on( 'keydown', function ( event ) {
			if ( event.key !== 'Escape' ) {
				return;
			}
			if ( running ) {
				requestCancel();
				return;
			}
			closeModal();
		} );

		$( 'body' ).append( $modal );
		return $modal;
	}

	function openConfirm( op, ids ) {
		var $m = getModal();

		pendingRun = { op: op, ids: ids };
		$m.data( 'reloadOnClose', false );
		$m.find( '.wbce-modal__message' ).text( confirmMessage( op, ids.length ) ).prop( 'hidden', false );
		$m.find( '.wbce-modal__dont-show' ).prop( 'hidden', op.action !== 'add' );
		$m.find( '.wbce-modal__dont-show-input' ).prop( 'checked', false );
		$m.find( '.wbce-modal__progress' ).prop( 'hidden', true );
		$m.find( '.wbce-modal__cancel, .wbce-modal__save' ).prop( 'hidden', false ).prop( 'disabled', false );
		$m.find( '.wbce-modal__close' ).prop( 'hidden', true );
		$m.prop( 'hidden', false );
		$m.find( '.wbce-modal__save' ).trigger( 'focus' );
	}

	function closeModal() {
		if ( running || ! $modal ) {
			return;
		}
		pendingRun = null;
		$modal.prop( 'hidden', true );
		$( '#bulk-edit [name="bulk_edit"]' ).trigger( 'focus' );
	}

	function onModalSave() {
		if ( ! pendingRun || running ) {
			return;
		}

		if ( pendingRun.op.action === 'add' && $modal.find( '.wbce-modal__dont-show-input' ).is( ':checked' ) ) {
			setSkipAddConfirm( true );
		}

		startProcessing( pendingRun.op, pendingRun.ids );
	}

	function setSkipAddConfirm( skip ) {
		l10n.skipAddConfirm = skip;
		$( '#bulk-edit .wbce-add-confirm-off' ).prop( 'hidden', ! skip );

		$.post( l10n.ajaxUrl, {
			action: 'wbce_set_add_confirm',
			nonce: l10n.nonce,
			skip: skip ? '1' : '0',
		} );
	}

	function showProgress( done, total ) {
		var $m = getModal();
		$m.find( '.wbce-modal__bar' ).attr( 'max', total ).val( done );
		$m.find( '.wbce-modal__status' ).text( formatMessage( l10n.progress, { '%1$d': done, '%2$d': total } ) );
	}

	function newRunId() {
		var id = ( Date.now().toString( 36 ) + Math.random().toString( 36 ).slice( 2 ) + Math.random().toString( 36 ).slice( 2 ) ).replace( /[^a-z0-9]/g, '' );
		return id.slice( 0, 20 );
	}

	function startProcessing( op, ids ) {
		var $m = getModal();
		var batchSize = parseInt( l10n.batchSize, 10 ) || 20;
		var batches = [];
		var i;

		for ( i = 0; i < ids.length; i += batchSize ) {
			batches.push( ids.slice( i, i + batchSize ) );
		}

		running = true;
		runSettled = false;
		cancelRequested = false;
		runHadSuccess = false;
		runUpdated = 0;
		runTotal = ids.length;
		runId = newRunId();
		pendingRun = null;

		$m.find( '.wbce-modal__message, .wbce-modal__dont-show, .wbce-modal__save, .wbce-modal__close' ).prop( 'hidden', true );
		$m.find( '.wbce-modal__cancel' ).prop( 'hidden', false ).prop( 'disabled', false );
		$m.find( '.wbce-modal__progress' ).prop( 'hidden', false );
		$m.prop( 'hidden', false );

		var processed = 0;

		showProgress( 0, ids.length );

		function runBatch( index ) {
			if ( cancelRequested ) {
				settleRun( 'cancel' );
				return;
			}

			if ( index >= batches.length ) {
				finishProcessing();
				return;
			}

			batchRequest = $.ajax( {
				url: l10n.ajaxUrl,
				method: 'POST',
				timeout: batchTimeout,
				data: {
					action: 'wbce_bulk_categories_batch',
					nonce: l10n.nonce,
					run_id: runId,
					is_first: index === 0 ? '1' : '0',
					is_last: index === batches.length - 1 ? '1' : '0',
					wbce_cat_action: op.action,
					wbce_cat_ids: op.catIds,
					wbce_replace_from: op.from,
					wbce_replace_to: op.to,
					product_ids: batches[ index ],
				},
			} )
				.done( function ( response ) {
					batchRequest = null;
					if ( cancelRequested ) {
						settleRun( 'cancel' );
						return;
					}
					if ( ! response || ! response.success || ! response.data ) {
						settleRun( 'error', response && response.data && response.data.message );
						return;
					}
					runHadSuccess = true;
					runUpdated += parseInt( response.data.updated, 10 ) || 0;
					processed += batches[ index ].length;
					showProgress( processed, ids.length );
					runBatch( index + 1 );
				} )
				.fail( function ( xhr, status ) {
					batchRequest = null;
					if ( cancelRequested || status === 'abort' ) {
						settleRun( 'cancel' );
						return;
					}
					var message = xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
					settleRun( 'error', message );
				} );
		}

		runBatch( 0 );
	}

	function requestCancel() {
		if ( ! running || cancelRequested ) {
			return;
		}
		cancelRequested = true;
		getModal().find( '.wbce-modal__cancel' ).prop( 'disabled', true );
		if ( batchRequest ) {
			batchRequest.abort();
			return;
		}
		settleRun( 'cancel' );
	}

	function finalizeRun( publish ) {
		if ( ! runId ) {
			return $.Deferred().resolve().promise();
		}
		return $.ajax( {
			url: l10n.ajaxUrl,
			method: 'POST',
			timeout: 20000,
			data: {
				action: 'wbce_finish_categories',
				nonce: l10n.nonce,
				run_id: runId,
				publish: publish ? '1' : '0',
			},
		} );
	}

	function settleRun( mode, serverMessage ) {
		if ( runSettled ) {
			return;
		}
		runSettled = true;
		running = false;

		var $m = getModal();
		var template = mode === 'cancel' ? l10n.cancelled : l10n.batchError;
		var text = formatMessage( template, { '%1$d': runUpdated, '%2$d': runTotal } );

		if ( serverMessage ) {
			text = serverMessage + ' ' + text;
		}

		$m.data( 'reloadOnClose', runHadSuccess );
		$m.find( '.wbce-modal__status' ).text( text );
		$m.find( '.wbce-modal__cancel, .wbce-modal__save' ).prop( 'hidden', true );
		$m.find( '.wbce-modal__close' ).prop( 'hidden', false ).prop( 'disabled', true );

		finalizeRun( runHadSuccess ).always( function () {
			$m.find( '.wbce-modal__close' ).prop( 'disabled', false ).trigger( 'focus' );
		} );
	}

	function finishProcessing() {
		if ( runSettled ) {
			return;
		}
		runSettled = true;
		running = false;

		var $m = getModal();

		if ( nativeDirty ) {
			$m.find( '.wbce-modal__status' ).text( l10n.savingNative );
			$m.find( '.wbce-modal__cancel' ).prop( 'hidden', true );
			submitNativeBulkEdit();
			return;
		}

		$m.find( '.wbce-modal__status' ).text( l10n.done );
		window.location.reload();
	}

	function submitNativeBulkEdit() {
		var button = $( '#bulk-edit' ).find( '[name="bulk_edit"]' ).get( 0 );

		if ( ! button ) {
			window.location.reload();
			return;
		}

		resetBulkCategoryAction();
		nativeCategoryInputs().prop( 'disabled', true );

		nativeSubmitting = true;
		button.click();
	}

	function onPostsFilterSubmit( event ) {
		if ( nativeSubmitting ) {
			return;
		}

		var $bulk = $( '#bulk-edit' );
		if ( ! $bulk.length || ! $bulk.is( ':visible' ) ) {
			return;
		}

		var action = currentAction();
		if ( ! action ) {
			return;
		}

		var submitter = event.originalEvent && event.originalEvent.submitter;
		var fromBulkButton = !! ( submitter && submitter.name === 'bulk_edit' );
		var focusInside = !! ( document.activeElement && $( document.activeElement ).closest( '#bulk-edit' ).length );

		if ( ! fromBulkButton && ! focusInside ) {
			return;
		}

		event.preventDefault();
		event.stopImmediatePropagation();

		if ( running ) {
			return;
		}

		var ids = selectedProductIds();
		if ( ! ids.length ) {
			return;
		}

		var op = collectOperation( action );
		if ( ! op ) {
			return;
		}

		if ( action === 'add' && l10n.skipAddConfirm ) {
			startProcessing( op, ids );
			return;
		}

		openConfirm( op, ids );
	}

	$( function () {
		$( document ).on( 'change input', '#bulk-edit :input', function () {
			var name = this.name || '';
			if ( name.indexOf( 'wbce_' ) === 0 || name === 'tax_input[product_cat][]' || name === 'bulk_edit' ) {
				return;
			}
			nativeDirty = true;
		} );

		$( document ).on( 'change', '#bulk-edit input[name="wbce_cat_action"]', function () {
			resetCategoryInputs();
			toggleCategoryFields();
		} );

		$( document ).on( 'click', '#bulk-edit .wbce-add-confirm-on', function () {
			setSkipAddConfirm( false );
		} );

		$( document ).on( 'submit', '#posts-filter', onPostsFilterSubmit );

		$( document ).on( 'click', '#doaction, #doaction2', function () {
			var selector = '#doaction' === this.id ? '#bulk-action-selector-top' : '#bulk-action-selector-bottom';
			if ( $( selector ).val() !== 'edit' ) {
				return;
			}

			fieldsLoaded = false;
			nativeDirty = false;
			resetBulkCategoryAction();
			resetCategoryInputs();
			toggleNativeProductCategories( false );

			window.setTimeout( function () {
				repositionWbcePanel();
				nativeDirty = false;
				toggleCategoryFields();
			}, 100 );
		} );
	} );
}( jQuery ) );
