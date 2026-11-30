/**
 * Settings Page Scripts
 * Handles debug log viewer and cleanup button functionality
 *
 * @package OptiBehavior
 */

(function() {
	var S = (typeof opti_behaviorSettings !== 'undefined' && opti_behaviorSettings.strings) ? opti_behaviorSettings.strings : {};
	/**
	 * Display a styled dismissible admin notice instead of native alert().
	 *
	 * @param {string} message  Text to show.
	 * @param {string} type     'success' | 'error' | 'warning' | 'info'
	 */
	function showOptiNotice(message, type) {
		var borderColors = { success: '#00a32a', error: '#d63638', warning: '#dba617', info: '#72aee6' };
		var border = borderColors[type] || borderColors.info;
		var notice = document.createElement('div');
		notice.style.cssText = 'position:fixed;top:40px;right:20px;z-index:999999;padding:12px 20px;'
			+ 'border-left:4px solid ' + border + ';background:#fff;'
			+ 'box-shadow:0 2px 8px rgba(0,0,0,.18);max-width:400px;font-size:13px;line-height:1.5;'
			+ 'border-radius:2px;word-wrap:break-word;';
		notice.textContent = message;
		document.body.appendChild(notice);
		setTimeout(function() {
			notice.style.transition = 'opacity .3s';
			notice.style.opacity = '0';
			setTimeout(function() { if (notice.parentNode) { notice.parentNode.removeChild(notice); } }, 350);
		}, 5000);
	}

	function keepActiveSettingsTabVisible() {
		var nav = document.querySelector('.settings-tab-nav');
		var active = nav ? nav.querySelector('.settings-tab-link.active') : null;
		if (!nav || !active || window.innerWidth > 1024) {
			return;
		}

		var navRect = nav.getBoundingClientRect();
		var activeRect = active.getBoundingClientRect();
		var offset = (activeRect.left + activeRect.width / 2) - (navRect.left + navRect.width / 2);
		nav.scrollTo({
			left: nav.scrollLeft + offset,
			behavior: 'smooth'
		});
	}

	// Debug Log Viewer Function
	function viewDebugLog() {
		var modal = document.getElementById("opti-behavior-log-viewer");
		var content = document.getElementById("opti-behavior-log-content");

		if (!modal || !content) {
			// console.error("Debug log viewer elements not found");
			return;
		}

		// Show modal
		modal.style.display = "block";
		content.textContent = S.loadingDebugLog || 'Loading debug log...';

		// Setup close button handler (if not already set)
		var closeBtn = modal.querySelector('.opti-behavior-log-close-btn');
		if (closeBtn && !closeBtn.hasAttribute('data-handler-attached')) {
			closeBtn.addEventListener('click', function() {
				modal.style.display = 'none';
			});
			closeBtn.setAttribute('data-handler-attached', 'true');
		}

		// Fetch log content via AJAX
		jQuery.ajax({
			url: ajaxurl,
			type: "POST",
			data: {
				action: "opti_behavior_get_debug_log",
				nonce: opti_behaviorSettings.viewLogNonce
			},
			success: function(response) {
				if (response.success) {
					content.textContent = response.data.log_content || (S.logFileEmpty || 'Log file is empty');
				} else {
					content.textContent = (S.errorLoadingLog || 'Error loading log: %s').replace('%s', response.data || (S.unknownError || 'Unknown error'));
				}
			},
			error: function(xhr, status, error) {
				content.textContent = (S.errorLoadingLog || 'Error loading log: %s').replace('%s', error);
			}
		});
	}

	// Attach event listener to view log button
	document.addEventListener('DOMContentLoaded', function() {
		var viewLogBtn = document.getElementById('opti-behavior-view-log-btn');
		if (viewLogBtn) {
			viewLogBtn.addEventListener('click', viewDebugLog);
		}
		keepActiveSettingsTabVisible();
	});

	// "Country database" block: the monthly switch runs its nonce-protected action (data-url).
	document.addEventListener('change', function(e) {
		var box = e.target;
		if (!box || box.id !== 'ob-geo-db-monthly') {
			return;
		}
		var url = box.getAttribute('data-url');
		if (!url) {
			return;
		}
		// One click, one request: the page reloads with the saved state.
		box.disabled = true;
		if (box.parentNode && box.parentNode.classList) {
			box.parentNode.classList.add('is-busy');
		}
		window.location.href = url;
	});

	window.addEventListener('resize', function() {
		window.clearTimeout(window.optiBehaviorSettingsTabTimer);
		window.optiBehaviorSettingsTabTimer = window.setTimeout(keepActiveSettingsTabVisible, 120);
	});

	// Handle delete form confirmations
	document.addEventListener('submit', function(e){
		// e.target is the form element when submit event fires
		var form = e.target;
		if(form && form.classList && form.classList.contains('optibehavior-delete-form')){
			var msg = form.getAttribute('data-confirm');
			if(msg && !confirm(msg)){
				e.preventDefault();
			} else {
				// Show success message after form submission
				var successMsg = form.getAttribute('data-success');
				if(successMsg) {
					// Store success message in sessionStorage to show after page reload
					sessionStorage.setItem('opti_behavior_success_msg', successMsg);
				}
			}
		}
	});

	// Display success message if stored in sessionStorage
	document.addEventListener('DOMContentLoaded', function() {
		var successMsg = sessionStorage.getItem('opti_behavior_success_msg');
		if(successMsg) {
			// Remove from sessionStorage
			sessionStorage.removeItem('opti_behavior_success_msg');
			// Show styled notice instead of native alert
			showOptiNotice(successMsg, 'success');
		}
	});

	// Cleanup Buttons Event Handlers
	jQuery(document).ready(function($) {
		// Delete Old Recordings by Date
		$("#cleanup_by_date_btn").on("click", function() {
			var date = $("#cleanup_before_date").val();
			if (!date) {
				showOptiNotice(S.selectDate || 'Please select a date', 'warning');
				return;
			}
			if (!confirm((S.confirmDeleteBefore || 'Are you sure you want to delete all recordings before %s?').replace('%s', date))) {
				return;
			}
			$(this).prop("disabled", true).text(S.deleting || 'Deleting...');
			$.ajax({
				url: ajaxurl,
				type: "POST",
				data: {
					action: "opti_behavior_cleanup_by_date",
					date: date,
					nonce: opti_behaviorSettings.cleanupNonce
				},
				success: function(response) {
					if (response.success) {
						showOptiNotice(response.data.message || (S.recordingsDeleted || 'Recordings deleted successfully'), 'success');
						location.reload();
					} else {
						showOptiNotice((S.errorColon || 'Error:') + ' ' + (response.data || (S.unknownError || 'Unknown error')), 'error');
						$("#cleanup_by_date_btn").prop("disabled", false).html("<span class=\"btn-icon\"><i data-lucide=\"trash-2\"></i></span> " + (S.deleteOldRecordings || 'Delete Old Recordings'));
						if (typeof lucide !== 'undefined') lucide.createIcons();
					}
				},
				error: function() {
					showOptiNotice(S.errorDeletingRecordings || 'Error deleting recordings', 'error');
					$("#cleanup_by_date_btn").prop("disabled", false).html("<span class=\"btn-icon\"><i data-lucide=\"trash-2\"></i></span> " + (S.deleteOldRecordings || 'Delete Old Recordings'));
					if (typeof lucide !== 'undefined') lucide.createIcons();
				}
			});
		});

		// Delete Short Recordings by Duration
		$("#cleanup_by_duration_btn").on("click", function() {
			var duration = $("#min_duration_seconds").val();
			if (!duration || duration < 1) {
				showOptiNotice(S.enterValidDuration || 'Please enter a valid duration', 'warning');
				return;
			}
			if (!confirm((S.confirmDeleteShorterThan || 'Are you sure you want to delete all recordings shorter than %s seconds?').replace('%s', duration))) {
				return;
			}
			$(this).prop("disabled", true).text(S.deleting || 'Deleting...');
			$.ajax({
				url: ajaxurl,
				type: "POST",
				data: {
					action: "opti_behavior_cleanup_by_duration",
					duration: duration,
					nonce: opti_behaviorSettings.cleanupNonce
				},
				success: function(response) {
					if (response.success) {
						showOptiNotice(response.data.message || (S.recordingsShortDeleted || 'Short recordings deleted successfully'), 'success');
						location.reload();
					} else {
						showOptiNotice((S.errorColon || 'Error:') + ' ' + (response.data || (S.unknownError || 'Unknown error')), 'error');
						$("#cleanup_by_duration_btn").prop("disabled", false).html("<span class=\"btn-icon\"><i data-lucide=\"trash-2\"></i></span> " + (S.deleteShortRecordings || 'Delete Short Recordings'));
						if (typeof lucide !== 'undefined') lucide.createIcons();
					}
				},
				error: function() {
					showOptiNotice(S.errorDeletingRecordings || 'Error deleting recordings', 'error');
					$("#cleanup_by_duration_btn").prop("disabled", false).html("<span class=\"btn-icon\"><i data-lucide=\"trash-2\"></i></span> " + (S.deleteShortRecordings || 'Delete Short Recordings'));
					if (typeof lucide !== 'undefined') lucide.createIcons();
				}
			});
		});

		// Delete Orphaned Files
		$("#cleanup_orphaned_files_btn").on("click", function() {
			if (!confirm(S.confirmDeleteOrphaned || 'Are you sure you want to delete all orphaned recording files? This cannot be undone.')) {
				return;
			}
			$(this).prop("disabled", true).text(S.deleting || 'Deleting...');
			$.ajax({
				url: ajaxurl,
				type: "POST",
				data: {
					action: "opti_behavior_cleanup_orphaned",
					nonce: opti_behaviorSettings.cleanupNonce
				},
				success: function(response) {
					if (response.success) {
						showOptiNotice(response.data.message || (S.orphanedFilesDeleted || 'Orphaned files deleted successfully'), 'success');
						location.reload();
					} else {
						showOptiNotice((S.errorColon || 'Error:') + ' ' + (response.data || (S.unknownError || 'Unknown error')), 'error');
						$("#cleanup_orphaned_files_btn").prop("disabled", false).html("<span class=\"btn-icon\"><i data-lucide=\"trash-2\"></i></span> " + (S.deleteOrphanedFiles || 'Delete Orphaned Files'));
						if (typeof lucide !== 'undefined') lucide.createIcons();
					}
				},
				error: function() {
					showOptiNotice(S.errorDeletingOrphaned || 'Error deleting orphaned files', 'error');
					$("#cleanup_orphaned_files_btn").prop("disabled", false).html("<span class=\"btn-icon\"><i data-lucide=\"trash-2\"></i></span> " + (S.deleteOrphanedFiles || 'Delete Orphaned Files'));
					if (typeof lucide !== 'undefined') lucide.createIcons();
				}
			});
		});

		// =========================================================
		// Spam Recalculation with Progress Bar
		// =========================================================

		// Store original spam settings values to detect changes
		var originalSpamSettings = {
			duration: $('input[name="opti_behavior_traffic[spam_duration_threshold]"]').val(),
			minScrolls: $('input[name="opti_behavior_traffic[spam_min_scrolls_threshold]"]').val(),
			minClicks: $('input[name="opti_behavior_traffic[spam_min_clicks_threshold]"]').val(),
			enabled: $('input[name="opti_behavior_traffic[spam_detection_enabled]"]').is(':checked')
		};

		// Handle traffic settings form submission
		$('button[name="opti_behavior_traffic_settings_submit"]').closest('form').on('submit', function(e) {
			// Get current values
			var currentSettings = {
				duration: $('input[name="opti_behavior_traffic[spam_duration_threshold]"]').val(),
				minScrolls: $('input[name="opti_behavior_traffic[spam_min_scrolls_threshold]"]').val(),
				minClicks: $('input[name="opti_behavior_traffic[spam_min_clicks_threshold]"]').val(),
				enabled: $('input[name="opti_behavior_traffic[spam_detection_enabled]"]').is(':checked')
			};

			// Check if spam settings changed
			var spamSettingsChanged = (
				currentSettings.duration !== originalSpamSettings.duration ||
				currentSettings.minScrolls !== originalSpamSettings.minScrolls ||
				currentSettings.minClicks !== originalSpamSettings.minClicks ||
				currentSettings.enabled !== originalSpamSettings.enabled
			);

			// If spam detection is enabled and settings changed, show progress bar
			if (currentSettings.enabled && spamSettingsChanged) {
				e.preventDefault();

				// Save settings first via AJAX, then recalculate.
				// jQuery serialize() does not include the clicked submit button, but the
				// PHP save handler uses opti_behavior_traffic_settings_submit to detect
				// this form. Add it explicitly so changed spam thresholds are persisted.
				var formData = $(this).serialize();
				if (formData.indexOf('opti_behavior_traffic_settings_submit=') === -1) {
					formData += '&opti_behavior_traffic_settings_submit=1';
				}

				// Show progress bar
				$('#spam-recalc-container').show();
				$('#spam-recalc-success').hide();

				// Disable submit button
				$('button[name="opti_behavior_traffic_settings_submit"]').prop('disabled', true).text(S.saving || 'Saving...');

				// First save the settings
				$.ajax({
					url: window.location.href,
					type: 'POST',
					data: formData,
					success: function() {
						// Settings saved, now start recalculation
						startSpamRecalculation();
					},
					error: function() {
						showOptiNotice(S.error || S.errorSavingSettings || 'Error saving settings. Please try again.', 'error');
						$('button[name="opti_behavior_traffic_settings_submit"]').prop('disabled', false).text(S.saveTrafficSettings || 'Save Traffic Settings');
						$('#spam-recalc-container').hide();
					}
				});
			}
		});

		/**
		 * Start spam recalculation process
		 */
		function startSpamRecalculation() {
			$('#spam-recalc-status').text(S.initializing || 'Initializing...');
			$('#spam-recalc-progress-bar').css('width', '0%');
			$('#spam-recalc-percent').text('0%');

			// Start the recalculation
			$.ajax({
				url: opti_behaviorSettings.ajaxUrl || ajaxurl,
				type: 'POST',
				data: {
					action: 'optibehavior_recalculate_spam',
					nonce: opti_behaviorSettings.settingsNonce,
					action_type: 'start',
					offset: 0,
					batch_size: 500
				},
				success: function(response) {
					if (response.success) {
						if (response.data.status === 'started') {
							// Begin batch processing
							processSpamBatch(0, response.data.total);
						} else if (response.data.status === 'completed') {
							// No sessions to process
							spamRecalcComplete(response.data.message);
						}
					} else {
						spamRecalcError(response.data ? response.data.message : (S.unknownError || 'Unknown error'));
					}
				},
				error: function(xhr, status, error) {
					spamRecalcError('AJAX error: ' + error);
				}
			});
		}

		/**
		 * Process a batch of sessions
		 */
		function processSpamBatch(offset, total) {
			$.ajax({
				url: opti_behaviorSettings.ajaxUrl || ajaxurl,
				type: 'POST',
				data: {
					action: 'optibehavior_recalculate_spam',
					nonce: opti_behaviorSettings.settingsNonce,
					action_type: 'recalculate',
					offset: offset,
					batch_size: 500
				},
				success: function(response) {
					if (response.success) {
						if (response.data.status === 'processing') {
							// Update progress bar
							var progress = response.data.progress;
							var processed = response.data.processed;
							var totalSessions = response.data.total;

							$('#spam-recalc-progress-bar').css('width', progress + '%');
							$('#spam-recalc-percent').text(progress + '%');
							$('#spam-recalc-status').text('Processing ' + (typeof OptiBehaviorLocale === 'object' ? OptiBehaviorLocale.number(processed) : String(processed)) + ' of ' + (typeof OptiBehaviorLocale === 'object' ? OptiBehaviorLocale.number(totalSessions) : String(totalSessions)) + ' sessions...');

							// Process next batch
							processSpamBatch(response.data.next_offset, totalSessions);
						} else if (response.data.status === 'completed') {
							spamRecalcComplete(response.data.message);
						}
					} else {
						spamRecalcError(response.data ? response.data.message : (S.unknownError || 'Unknown error'));
					}
				},
				error: function(xhr, status, error) {
					spamRecalcError('AJAX error: ' + error);
				}
			});
		}

		/**
		 * Handle successful completion
		 */
		function spamRecalcComplete(message) {
			$('#spam-recalc-progress-bar').css('width', '100%');
			$('#spam-recalc-percent').text('100%');
			$('#spam-recalc-status').text(S.complete || 'Complete!');

			// Hide progress bar after a moment
			setTimeout(function() {
				$('#spam-recalc-container').hide();
				$('#spam-recalc-success').show();
				$('#spam-recalc-success-msg').text(message || S.completed);

				// Update original settings to current values
				originalSpamSettings = {
					duration: $('input[name="opti_behavior_traffic[spam_duration_threshold]"]').val(),
					minScrolls: $('input[name="opti_behavior_traffic[spam_min_scrolls_threshold]"]').val(),
					minClicks: $('input[name="opti_behavior_traffic[spam_min_clicks_threshold]"]').val(),
					enabled: $('input[name="opti_behavior_traffic[spam_detection_enabled]"]').is(':checked')
				};

				// Re-enable submit button
				$('button[name="opti_behavior_traffic_settings_submit"]').prop('disabled', false).text(S.saveTrafficSettings || 'Save Traffic Settings');
			}, 500);
		}

		/**
		 * Handle error
		 */
		function spamRecalcError(message) {
			$('#spam-recalc-container').hide();
			showOptiNotice((S.error || 'Error') + ' ' + message, 'error');
			$('button[name="opti_behavior_traffic_settings_submit"]').prop('disabled', false).text(S.saveTrafficSettings || 'Save Traffic Settings');
		}

		// =========================================================
		// Delete All Data with Progress Modal
		// =========================================================

		var $deleteModal = $('#opti-behavior-delete-modal');
		var $deleteBtn = $('#opti-behavior-delete-all-btn');
		var $confirmBtn = $('#opti-behavior-confirm-delete-btn');
		var $confirmStep = $('#opti-behavior-delete-confirm');
		var $progressStep = $('#opti-behavior-delete-progress');
		var $completeStep = $('#opti-behavior-delete-complete');
		var $toggleAllLink = $('#opti-behavior-toggle-all-categories');
		var $categoryChecks = $('.danger-category-check');
		var selectedCategories = [];
		var $sizeBadges = $('.danger-category-size');
		var $totalSizeEl = $('#opti-behavior-danger-total-size');
		var $selectedSizeEl = $('#opti-behavior-danger-selected-size');
		// Bytes per category (DB + files), filled by loadDangerZoneSizes().
		var categoryBytes = {};

		/**
		 * Same units as the PHP format_danger_zone_size().
		 *
		 * @param {number} bytes Size in bytes.
		 * @return {string}
		 */
		function formatDangerZoneSize(bytes) {
			var units = ['B', 'KB', 'MB', 'GB', 'TB'];
			bytes = Math.max(parseInt(bytes, 10) || 0, 0);
			var pow = bytes ? Math.floor(Math.log(bytes) / Math.log(1024)) : 0;
			pow = Math.min(pow, units.length - 1);
			return (Math.round((bytes / Math.pow(1024, pow)) * 100) / 100) + ' ' + units[pow];
		}

		/**
		 * "Selected: N" = storage of the checked categories (0 when none).
		 */
		function updateSelectedSize() {
			if (!$selectedSizeEl.length) {
				return;
			}
			var total = 0;
			var known = true;
			$categoryChecks.filter(':checked').each(function() {
				var key = $(this).data('category');
				if (Object.prototype.hasOwnProperty.call(categoryBytes, key)) {
					total += categoryBytes[key];
				} else {
					known = false;
				}
			});
			$selectedSizeEl.text(known ? (S.sizeSelectedLabel || 'Selected:') + ' ' + formatDangerZoneSize(total) : '');
		}

		/**
		 * Fetch per-category storage sizes (DB + files) asynchronously so the
		 * settings page paints instantly. Server response is transient-cached.
		 *
		 * @param {boolean} force Bypass the server-side cache.
		 */
		function loadDangerZoneSizes(force) {
			if (!$sizeBadges.length || typeof opti_behaviorSettings === 'undefined' || !opti_behaviorSettings.dangerSizesNonce) {
				return;
			}

			$sizeBadges.addClass('is-loading').text('…');

			$.ajax({
				url: opti_behaviorSettings.ajaxUrl || ajaxurl,
				type: 'POST',
				data: {
					action: 'optibehavior_get_danger_zone_sizes',
					nonce: opti_behaviorSettings.dangerSizesNonce,
					refresh: force ? '1' : '0'
				},
				success: function(response) {
					if (!response || !response.success || !response.data || !response.data.categories) {
						$sizeBadges.removeClass('is-loading').text('');
						return;
					}

					var categories = response.data.categories;
					var filesPending = !!response.data.files_pending;
					var pendingText = S.sizeFilesPending || 'calculating…';
					$sizeBadges.removeClass('is-loading').each(function() {
						var $badge = $(this);
						var info = categories[$badge.data('category')];
						if (!info) {
							$badge.text('');
							return;
						}
						if (!(filesPending && info.has_files)) {
							categoryBytes[$badge.data('category')] = parseInt(info.total_bytes, 10) || 0;
						}

						var parts = [(S.sizeDbLabel || 'DB') + ' ' + info.db_human];
						if (info.has_files) {
							parts.push((S.sizeFilesLabel || 'Files') + ' ' + (filesPending ? pendingText : info.files_human));
						}
						$badge.text(parts.join(' · '));
					});

					updateSelectedSize();

					var totals = response.data.totals;
					if (filesPending) {
						// OPT-1944: the folder scan is not finished; finish it in
						// steps, then ask for the sizes again (served from cache).
						if ($totalSizeEl.length) {
							$totalSizeEl.text((S.sizeTotalLabel || 'Total storage:') + ' ' + (S.sizeDbLabel || 'DB') + ' ' + totals.db_human + ' · ' + (S.sizeFilesLabel || 'Files') + ' ' + pendingText);
						}
						finishDangerZoneFileScan(0);
					} else if ($totalSizeEl.length && totals && totals.total_human) {
						$totalSizeEl.text(
							(S.sizeTotalLabel || 'Total storage:') + ' ' + totals.total_human +
							' (' + (S.sizeDbLabel || 'DB') + ' ' + totals.db_human +
							' · ' + (S.sizeFilesLabel || 'Files') + ' ' + totals.files_human + ')'
						);
					}
				},
				error: function() {
					// Silent fail: sizes are informational, never break the page.
					$sizeBadges.removeClass('is-loading').text('');
				}
			});
		}

		/**
		 * Run the batched folder scan to its end (same endpoint as Storage
		 * Stats), then reload the sizes. Failure = the badges keep "calculating"
		 * replaced by "—": sizes are informational, never block the page.
		 */
		var dangerZoneScanReloads = 0;

		function finishDangerZoneFileScan(tries) {
			if (!opti_behaviorSettings.storageStatsNonce || tries > 400) {
				$sizeBadges.each(function() { $(this).text($(this).text().replace(S.sizeFilesPending || 'calculating…', '—')); });
				return;
			}
			$.ajax({
				url: opti_behaviorSettings.ajaxUrl || ajaxurl,
				type: 'POST',
				data: { action: 'optibehavior_storage_stats_files', nonce: opti_behaviorSettings.storageStatsNonce, restart: '0' }
			}).done(function(response) {
				var state = response && response.data ? response.data.state : '';
				if (response && response.success && (state === 'done' || !state)) {
					// Guard: a result the server cannot keep must not loop forever.
					if (++dangerZoneScanReloads <= 3) { loadDangerZoneSizes(false); }
				} else if (state === 'running' || state === 'busy') {
					setTimeout(function() { finishDangerZoneFileScan(tries + 1); }, state === 'busy' ? 1500 : 0);
				} else {
					finishDangerZoneFileScan(401);
				}
			}).fail(function() {
				finishDangerZoneFileScan(401);
			});
		}

		// Kick off the async size fetch once the danger-zone markup is present.
		loadDangerZoneSizes(false);

		// =========================================================
		// Global "Repair Heatmap Sync" (Danger Zone -> Smart Data Cleanup)
		// Option A: recompute-only. The AJAX handler bounds each request to
		// (by default) 100 pages ordered by page_id; `has_more` just flags
		// that more pages exist beyond that bound (it is not a resumable
		// cursor), so this is a single request per click, not a chained loop.
		// =========================================================
		var $repairBtn = $('#opti-behavior-repair-heatmap-sync-btn');
		var $repairStatus = $('#opti-behavior-repair-heatmap-sync-status');

		$repairBtn.on('click', function() {
			if ($repairBtn.prop('disabled')) { return; }
			$repairBtn.prop('disabled', true);
			$repairStatus.text(S.repairing || 'Repairing…');

			$.ajax({
				url: opti_behaviorSettings.ajaxUrl || ajaxurl,
				type: 'POST',
				data: {
					action: 'opti_behavior_repair_heatmap_sync',
					nonce: opti_behaviorSettings.dashboardNonce
				},
				success: function(response) {
					$repairBtn.prop('disabled', false);
					$repairStatus.text('');

					if (!response || !response.success || !response.data) {
						showOptiNotice(S.repairError || 'Error repairing heatmap sync. Please try again.', 'error');
						return;
					}

					var counts = response.data.counts || {};
					var pagesChecked = Object.keys(counts).length;
					var message = (S.repairComplete || 'Heatmap sync repaired for %d page(s).').replace('%d', pagesChecked);
					if (response.data.has_more) {
						message += ' ' + (S.repairHasMore || 'More pages remain; run again to continue.');
					}
					showOptiNotice(message, 'success');
				},
				error: function(xhr, status, error) {
					$repairBtn.prop('disabled', false);
					$repairStatus.text('');
					showOptiNotice((S.ajaxError || 'AJAX error') + ': ' + error, 'error');
				}
			});
		});

		// =========================================================
		// "Rebuild Heatmap Registry From Files" (Danger Zone -> Smart Data
		// Cleanup). Admin-triggered background pass: start/pause/resume/abort
		// AJAX actions only flip options and schedule bounded cron ticks; this
		// UI polls a progress OPTION every few seconds (zero disk cost) and
		// renders a bar + final summary. Safe to navigate away mid-run.
		// =========================================================
		var $rebuildWidget = $('#opti-behavior-heatmap-rebuild-widget');
		if ($rebuildWidget.length) {
			var $rbStart = $('#opti-behavior-heatmap-rebuild-start-btn');
			var $rbPause = $('#opti-behavior-heatmap-rebuild-pause-btn');
			var $rbResume = $('#opti-behavior-heatmap-rebuild-resume-btn');
			var $rbAbort = $('#opti-behavior-heatmap-rebuild-abort-btn');
			var $rbRow = $('#opti-behavior-heatmap-rebuild-progress-row');
			var $rbFill = $('#opti-behavior-heatmap-rebuild-progress-fill');
			var $rbText = $('#opti-behavior-heatmap-rebuild-progress-text');
			var $rbSummary = $('#opti-behavior-heatmap-rebuild-summary');
			var rbPollTimer = null;
			var RB_POLL_MS = 4000;

			function rbSummaryText(p) {
				return (S.rebuildSummary || 'Pages inserted: %1$d · spam-excluded: %2$d · bot-only skipped: %3$d · already registered: %4$d · no valid data: %5$d')
					.replace('%1$d', p.inserted || 0)
					.replace('%2$d', p.skipped_spam || 0)
					.replace('%3$d', p.skipped_bot || 0)
					.replace('%4$d', p.skipped_existing || 0)
					.replace('%5$d', p.skipped_invalid || 0);
			}

			function rbRender(p) {
				p = p || {};
				var state = p.state || 'idle';
				var total = parseInt(p.total_dirs, 10) || 0;
				var scanned = parseInt(p.scanned, 10) || 0;
				var running = (state === 'running' || state === 'pending');
				var pct = total > 0 ? Math.min(100, Math.round((scanned / total) * 100)) : (state === 'complete' ? 100 : 0);

				$rbStart.toggle(!running && state !== 'paused');
				$rbPause.toggle(running);
				$rbResume.toggle(state === 'paused');
				$rbAbort.toggle(running || state === 'paused');
				$rbRow.css('display', (running || state === 'paused' || state === 'complete' || state === 'aborted') ? 'flex' : 'none');
				$rbFill.css('width', pct + '%');

				if (running) {
					$rbText.text((S.rebuildScanning || 'Scanning %1$d of %2$d folders…')
						.replace('%1$d', scanned)
						.replace('%2$d', total > 0 ? total : '…'));
				} else if (state === 'paused') {
					$rbText.text(S.rebuildPaused || 'Paused — progress is saved.');
				} else if (state === 'aborted') {
					$rbText.text(S.rebuildAborted || 'Aborted.');
				} else if (state === 'complete') {
					$rbText.text(S.rebuildComplete || 'Rebuild complete.');
				} else {
					$rbText.text('');
				}

				var showSummary = (state === 'complete' || state === 'aborted' || running || state === 'paused') && scanned > 0;
				$rbSummary.toggle(showSummary).text(showSummary ? rbSummaryText(p) : '');

				if (running) {
					rbSchedulePoll();
				} else {
					rbStopPoll();
				}
			}

			function rbStopPoll() {
				if (rbPollTimer) {
					clearTimeout(rbPollTimer);
					rbPollTimer = null;
				}
			}

			function rbSchedulePoll() {
				rbStopPoll();
				rbPollTimer = setTimeout(rbPoll, RB_POLL_MS);
			}

			function rbPoll() {
				$.ajax({
					url: opti_behaviorSettings.ajaxUrl || ajaxurl,
					type: 'POST',
					data: {
						action: 'optibehavior_heatmap_rebuild_progress',
						nonce: opti_behaviorSettings.dashboardNonce
					},
					success: function(response) {
						if (response && response.success && response.data && response.data.progress) {
							rbRender(response.data.progress);
						} else {
							rbSchedulePoll(); // Transient hiccup: keep polling.
						}
					},
					error: function() {
						rbSchedulePoll(); // Network blip: keep polling.
					}
				});
			}

			function rbAction(action, extra, onDone) {
				$.ajax({
					url: opti_behaviorSettings.ajaxUrl || ajaxurl,
					type: 'POST',
					data: $.extend({
						action: action,
						nonce: opti_behaviorSettings.dashboardNonce
					}, extra || {}),
					success: function(response) {
						if (response && response.success && response.data && response.data.progress) {
							rbRender(response.data.progress);
							if (onDone) { onDone(true); }
							return;
						}
						var msg = (response && response.data && response.data.message) ? response.data.message : (S.rebuildError || 'Rebuild request failed. Please try again.');
						showOptiNotice(msg, 'error');
						if (onDone) { onDone(false); }
					},
					error: function(xhr, status, error) {
						showOptiNotice((S.ajaxError || 'AJAX error') + ': ' + error, 'error');
						if (onDone) { onDone(false); }
					}
				});
			}

			$rbStart.on('click', function() {
				if (!window.confirm(S.rebuildConfirmStart || 'Start rebuilding the heatmap registry from files? This runs in the background and never deletes any data.')) {
					return;
				}
				$rbStart.prop('disabled', true);
				$rbSummary.hide().text('');
				rbAction('optibehavior_heatmap_rebuild_start', {}, function() {
					$rbStart.prop('disabled', false);
					rbSchedulePoll();
				});
			});

			$rbPause.on('click', function() {
				rbAction('optibehavior_heatmap_rebuild_control', { op: 'pause' });
			});

			$rbResume.on('click', function() {
				rbAction('optibehavior_heatmap_rebuild_control', { op: 'resume' }, function(ok) {
					if (ok) { rbSchedulePoll(); }
				});
			});

			$rbAbort.on('click', function() {
				if (!window.confirm(S.rebuildConfirmAbort || 'Abort the rebuild? Progress made so far is kept; a new start rescans from the beginning.')) {
					return;
				}
				rbAction('optibehavior_heatmap_rebuild_control', { op: 'abort' });
			});

			// Initial state from the server-rendered snapshot; resumes polling
			// automatically when a pass is already running in the background.
			var rbInitial = {};
			try {
				rbInitial = JSON.parse($rebuildWidget.attr('data-progress') || '{}');
			} catch (e) {
				rbInitial = {};
			}
			rbRender(rbInitial);
		}

		// =========================================================
		// "Archived Heatmap Data Report" (`_orphaned/` dry-run, Option C
		// phase 1). REPORT-ONLY background pass: same start/pause/resume/abort
		// + option-polling shape as the rebuild widget above, but nothing is
		// ever restored, moved, or written to the database. Renders the final
		// report (eligible dirs, session totals, unknown share, URL sample).
		// =========================================================
		var $orWidget = $('#opti-behavior-heatmap-orphan-report-widget');
		if ($orWidget.length) {
			var $orStart = $('#opti-behavior-heatmap-orphan-report-start-btn');
			var $orPause = $('#opti-behavior-heatmap-orphan-report-pause-btn');
			var $orResume = $('#opti-behavior-heatmap-orphan-report-resume-btn');
			var $orAbort = $('#opti-behavior-heatmap-orphan-report-abort-btn');
			var $orRow = $('#opti-behavior-heatmap-orphan-report-progress-row');
			var $orFill = $('#opti-behavior-heatmap-orphan-report-progress-fill');
			var $orText = $('#opti-behavior-heatmap-orphan-report-progress-text');
			var $orSummary = $('#opti-behavior-heatmap-orphan-report-summary');
			var $orSample = $('#opti-behavior-heatmap-orphan-report-sample');
			var orPollTimer = null;
			var OR_POLL_MS = 4000;

			function orSummaryText(p) {
				var sessionsTotal = parseInt(p.sessions_total, 10) || 0;
				var sessionsUnknown = parseInt(p.sessions_unknown, 10) || 0;
				var unknownPct = sessionsTotal > 0 ? Math.round((sessionsUnknown / sessionsTotal) * 100) : 0;
				return (S.orphanSummary || 'Eligible for restore: %1$d folders · still live (skipped): %2$d · unreadable: %3$d · sessions: %4$d (%5$d%% unknown to the database)')
					.replace('%1$d', p.eligible || 0)
					.replace('%2$d', p.skipped_surviving || 0)
					.replace('%3$d', p.skipped_invalid || 0)
					.replace('%4$d', sessionsTotal)
					.replace('%5$d', unknownPct);
			}

			function orRenderSample(p) {
				var sample = (p && p.sample && p.sample.length) ? p.sample : [];
				$orSample.empty();
				if (!sample.length) {
					$orSample.hide();
					return;
				}
				var $title = $('<p class="smart-cleanup-description" style="margin-bottom:4px;"></p>')
					.text(S.orphanSampleTitle || 'Sample of restorable pages:');
				var $list = $('<ul style="margin:0 0 0 18px;list-style:disc;"></ul>');
				$.each(sample, function(i, item) {
					var line = (S.orphanSampleItem || '%1$s — %2$d session(s), %3$d unknown')
						.replace('%1$s', String(item.url || item.dir || ''))
						.replace('%2$d', parseInt(item.sessions, 10) || 0)
						.replace('%3$d', parseInt(item.unknown, 10) || 0);
					$list.append($('<li class="smart-cleanup-description" style="margin:0;"></li>').text(line));
				});
				$orSample.append($title).append($list).show();
			}

			function orRender(p) {
				p = p || {};
				var state = p.state || 'idle';
				var total = parseInt(p.total_dirs, 10) || 0;
				var scanned = parseInt(p.scanned, 10) || 0;
				var running = (state === 'running' || state === 'pending');
				var pct = total > 0 ? Math.min(100, Math.round((scanned / total) * 100)) : (state === 'complete' ? 100 : 0);

				$orStart.toggle(!running && state !== 'paused');
				$orPause.toggle(running);
				$orResume.toggle(state === 'paused');
				$orAbort.toggle(running || state === 'paused');
				$orRow.css('display', (running || state === 'paused' || state === 'complete' || state === 'aborted') ? 'flex' : 'none');
				$orFill.css('width', pct + '%');

				if (running) {
					$orText.text((S.orphanScanning || 'Scanning %1$d of %2$d archived folders…')
						.replace('%1$d', scanned)
						.replace('%2$d', total > 0 ? total : '…'));
				} else if (state === 'paused') {
					$orText.text(S.orphanPaused || 'Paused — progress is saved.');
				} else if (state === 'aborted') {
					$orText.text(S.orphanAborted || 'Aborted.');
				} else if (state === 'complete') {
					$orText.text(S.orphanComplete || 'Archive scan complete. Nothing was restored or modified.');
				} else {
					$orText.text('');
				}

				var showSummary = (state === 'complete' || state === 'aborted' || running || state === 'paused') && scanned > 0;
				$orSummary.toggle(showSummary).text(showSummary ? orSummaryText(p) : '');
				if (showSummary) {
					orRenderSample(p);
				} else {
					$orSample.hide().empty();
				}

				if (running) {
					orSchedulePoll();
				} else {
					orStopPoll();
				}
			}

			function orStopPoll() {
				if (orPollTimer) {
					clearTimeout(orPollTimer);
					orPollTimer = null;
				}
			}

			function orSchedulePoll() {
				orStopPoll();
				orPollTimer = setTimeout(orPoll, OR_POLL_MS);
			}

			function orPoll() {
				$.ajax({
					url: opti_behaviorSettings.ajaxUrl || ajaxurl,
					type: 'POST',
					data: {
						action: 'optibehavior_heatmap_orphan_report_progress',
						nonce: opti_behaviorSettings.dashboardNonce
					},
					success: function(response) {
						if (response && response.success && response.data && response.data.progress) {
							orRender(response.data.progress);
						} else {
							orSchedulePoll(); // Transient hiccup: keep polling.
						}
					},
					error: function() {
						orSchedulePoll(); // Network blip: keep polling.
					}
				});
			}

			function orAction(action, extra, onDone) {
				$.ajax({
					url: opti_behaviorSettings.ajaxUrl || ajaxurl,
					type: 'POST',
					data: $.extend({
						action: action,
						nonce: opti_behaviorSettings.dashboardNonce
					}, extra || {}),
					success: function(response) {
						if (response && response.success && response.data && response.data.progress) {
							orRender(response.data.progress);
							if (onDone) { onDone(true); }
							return;
						}
						var msg = (response && response.data && response.data.message) ? response.data.message : (S.orphanError || 'Archive scan request failed. Please try again.');
						showOptiNotice(msg, 'error');
						if (onDone) { onDone(false); }
					},
					error: function(xhr, status, error) {
						showOptiNotice((S.ajaxError || 'AJAX error') + ': ' + error, 'error');
						if (onDone) { onDone(false); }
					}
				});
			}

			$orStart.on('click', function() {
				if (!window.confirm(S.orphanConfirmStart || 'Scan the archived heatmap data? This is a report only — it runs in the background and never restores, moves, or deletes anything.')) {
					return;
				}
				$orStart.prop('disabled', true);
				$orSummary.hide().text('');
				$orSample.hide().empty();
				orAction('optibehavior_heatmap_orphan_report_start', {}, function() {
					$orStart.prop('disabled', false);
					orSchedulePoll();
				});
			});

			$orPause.on('click', function() {
				orAction('optibehavior_heatmap_orphan_report_control', { op: 'pause' });
			});

			$orResume.on('click', function() {
				orAction('optibehavior_heatmap_orphan_report_control', { op: 'resume' }, function(ok) {
					if (ok) { orSchedulePoll(); }
				});
			});

			$orAbort.on('click', function() {
				if (!window.confirm(S.orphanConfirmAbort || 'Abort the archive scan? The partial report is kept; a new scan starts from the beginning.')) {
					return;
				}
				orAction('optibehavior_heatmap_orphan_report_control', { op: 'abort' });
			});

			// Initial state from the server-rendered snapshot; resumes polling
			// automatically when a pass is already running in the background.
			var orInitial = {};
			try {
				orInitial = JSON.parse($orWidget.attr('data-progress') || '{}');
			} catch (e) {
				orInitial = {};
			}
			orRender(orInitial);
		}

		// =========================================================
		// "Restore Archived Heatmap Data" (`_orphaned/` restore, Phase C
		// recovery tooling). Client-driven batched loop: each AJAX request
		// moves a bounded number of archive folders back into the live tree
		// and returns the persisted progress; the loop repeats until the
		// server reports the pass complete. The server-side cursor makes the
		// pass resumable — restarting after an interruption continues where
		// it stopped. On completion the SERVER marks restored pages stale,
		// flushes caches, and starts the registry rebuild.
		// =========================================================
		var $resWidget = $('#opti-behavior-heatmap-orphan-restore-widget');
		if ($resWidget.length) {
			var $resStart = $('#opti-behavior-heatmap-orphan-restore-start-btn');
			var $resRow = $('#opti-behavior-heatmap-orphan-restore-progress-row');
			var $resFill = $('#opti-behavior-heatmap-orphan-restore-progress-fill');
			var $resText = $('#opti-behavior-heatmap-orphan-restore-progress-text');
			var $resSummary = $('#opti-behavior-heatmap-orphan-restore-summary');

			function resSummaryText(p) {
				return (S.orphanRestoreSummary || 'Folders restored: %1$d · merged into live data: %2$d · files moved: %3$d · files kept live (skipped): %4$d · failed: %5$d')
					.replace('%1$d', parseInt(p.dirs_restored, 10) || 0)
					.replace('%2$d', parseInt(p.dirs_merged, 10) || 0)
					.replace('%3$d', parseInt(p.files_restored, 10) || 0)
					.replace('%4$d', parseInt(p.files_skipped, 10) || 0)
					.replace('%5$d', parseInt(p.failed, 10) || 0);
			}

			function resRender(p, running) {
				p = p || {};
				var state = p.state || 'idle';
				var total = parseInt(p.total_dirs, 10) || 0;
				var scanned = parseInt(p.scanned, 10) || 0;
				var pct = total > 0 ? Math.min(100, Math.round((scanned / total) * 100)) : (state === 'complete' ? 100 : 0);

				$resRow.css('display', (running || state === 'running' || state === 'complete') ? 'flex' : 'none');
				$resFill.css('width', pct + '%');

				if (running) {
					$resText.text((S.orphanRestoreRunning || 'Restoring %1$d of %2$d archived folders…')
						.replace('%1$d', scanned)
						.replace('%2$d', total > 0 ? total : '…'));
				} else if (state === 'complete') {
					$resText.text(S.orphanRestoreComplete || 'Restore complete. Restored pages are being refreshed and the registry rebuild has started.');
				} else {
					$resText.text('');
				}

				var showSummary = scanned > 0 && (running || state === 'complete' || state === 'running');
				$resSummary.toggle(showSummary).text(showSummary ? resSummaryText(p) : '');
			}

			function resFail(message) {
				$resStart.prop('disabled', false);
				showOptiNotice(message || S.orphanRestoreError || 'Archive restore request failed. Please try again.', 'error');
			}

			function resBatch(op) {
				$.ajax({
					url: opti_behaviorSettings.ajaxUrl || ajaxurl,
					type: 'POST',
					data: {
						action: 'optibehavior_heatmap_orphan_restore_batch',
						nonce: opti_behaviorSettings.dashboardNonce,
						op: op
					},
					success: function(response) {
						if (!response || !response.success || !response.data || !response.data.result) {
							resFail(response && response.data && response.data.message ? response.data.message : null);
							return;
						}
						var result = response.data.result;
						var progress = response.data.progress || {};
						if (result.locked) {
							// Another maintenance pass holds the lock — retry shortly.
							$resText.text(S.orphanRestoreWaiting || 'Waiting for another maintenance task to finish…');
							setTimeout(function() { resBatch('batch'); }, 5000);
							return;
						}
						if (result.complete) {
							resRender(progress, false);
							$resStart.prop('disabled', false);
							showOptiNotice(S.orphanRestoreComplete || 'Restore complete. Restored pages are being refreshed and the registry rebuild has started.', 'success');
							return;
						}
						resRender(progress, true);
						resBatch('batch');
					},
					error: function(xhr, status, error) {
						resFail((S.ajaxError || 'AJAX error') + ': ' + error);
					}
				});
			}

			$resStart.on('click', function() {
				if (!window.confirm(S.orphanRestoreConfirm || 'Restore the archived heatmap data back into the live data directory? Existing live files are never overwritten, and nothing is deleted. This may take a while on large archives.')) {
					return;
				}
				$resStart.prop('disabled', true);
				$resSummary.hide().text('');
				resRender({ state: 'running' }, true);
				resBatch('start');
			});

			// Initial state from the server-rendered snapshot (e.g. a completed
			// or interrupted earlier pass).
			var resInitial = {};
			try {
				resInitial = JSON.parse($resWidget.attr('data-progress') || '{}');
			} catch (e) {
				resInitial = {};
			}
			resRender(resInitial, false);
		}

		// =========================================================
		// "Re-evaluate Spam Flags" (Phase C recovery tooling). Client-driven
		// batched loop over sessions flagged spam for `few_clicks`: each AJAX
		// request re-classifies one bounded batch through the canonical
		// classifier and returns a compound (time, id) cursor; the loop chains
		// requests until the scan is exhausted. Downgrades to human only —
		// never deletes anything.
		// =========================================================
		var $rsWidget = $('#opti-behavior-reevaluate-spam-widget');
		if ($rsWidget.length) {
			var $rsStart = $('#opti-behavior-reevaluate-spam-start-btn');
			var $rsRow = $('#opti-behavior-reevaluate-spam-progress-row');
			var $rsFill = $('#opti-behavior-reevaluate-spam-progress-fill');
			var $rsText = $('#opti-behavior-reevaluate-spam-progress-text');
			var $rsSummary = $('#opti-behavior-reevaluate-spam-summary');
			var rsTotals = { total: 0, processed: 0, changed: 0 };

			function rsRenderProgress() {
				var pct = rsTotals.total > 0 ? Math.min(100, Math.round((rsTotals.processed / rsTotals.total) * 100)) : 0;
				$rsRow.css('display', 'flex');
				$rsFill.css('width', pct + '%');
				$rsText.text((S.reevalSpamProcessing || 'Re-evaluating %1$d of %2$d flagged sessions…')
					.replace('%1$d', rsTotals.processed)
					.replace('%2$d', rsTotals.total > 0 ? rsTotals.total : '…'));
			}

			function rsFail(message) {
				$rsStart.prop('disabled', false);
				showOptiNotice(message || S.reevalSpamError || 'Spam re-evaluation request failed. Please try again.', 'error');
			}

			function rsBatch(op, cursor) {
				var data = {
					action: 'optibehavior_reevaluate_spam_flags',
					nonce: opti_behaviorSettings.dashboardNonce,
					op: op
				};
				if (cursor && cursor.time && cursor.id) {
					data.cursor_time = cursor.time;
					data.cursor_id = cursor.id;
				}
				$.ajax({
					url: opti_behaviorSettings.ajaxUrl || ajaxurl,
					type: 'POST',
					data: data,
					success: function(response) {
						if (!response || !response.success || !response.data) {
							rsFail(response && response.data && response.data.message ? response.data.message : null);
							return;
						}
						var d = response.data;
						if (typeof d.total !== 'undefined') {
							rsTotals.total = parseInt(d.total, 10) || 0;
						}
						rsTotals.processed += parseInt(d.processed, 10) || 0;
						rsTotals.changed += parseInt(d.changed, 10) || 0;
						rsRenderProgress();
						if (d.done) {
							$rsFill.css('width', '100%');
							$rsText.text(S.reevalSpamComplete || 'Re-evaluation complete.');
							$rsSummary.show().text((S.reevalSpamSummary || 'Sessions re-checked: %1$d · restored to human: %2$d')
								.replace('%1$d', rsTotals.processed)
								.replace('%2$d', rsTotals.changed));
							$rsStart.prop('disabled', false);
							showOptiNotice((S.reevalSpamSummary || 'Sessions re-checked: %1$d · restored to human: %2$d')
								.replace('%1$d', rsTotals.processed)
								.replace('%2$d', rsTotals.changed), 'success');
							return;
						}
						rsBatch('batch', d.cursor);
					},
					error: function(xhr, status, error) {
						rsFail((S.ajaxError || 'AJAX error') + ': ' + error);
					}
				});
			}

			$rsStart.on('click', function() {
				if (!window.confirm(S.reevalSpamConfirm || 'Re-evaluate the sessions flagged as spam for having too few clicks? Sessions with real click evidence are restored to human; nothing is deleted.')) {
					return;
				}
				$rsStart.prop('disabled', true);
				$rsSummary.hide().text('');
				rsTotals = { total: 0, processed: 0, changed: 0 };
				rsRenderProgress();
				rsBatch('start', null);
			});
		}

		// =========================================================
		// "Archived Heatmap Data Retention" (Danger Zone). Saving only writes
		// the retention option and re-arms/clears the daily purge cron —
		// nothing is scanned or deleted from this request.
		// =========================================================
		var $opSaveBtn = $('#opti-behavior-heatmap-orphan-purge-save-btn');
		if ($opSaveBtn.length) {
			$opSaveBtn.on('click', function() {
				var days = parseInt($('#sc-orphan-purge-retention').val(), 10);
				if (isNaN(days) || days < 0) {
					days = 0;
				}
				var $opStatus = $('#opti-behavior-heatmap-orphan-purge-status');
				$opSaveBtn.prop('disabled', true);
				$.ajax({
					url: opti_behaviorSettings.ajaxUrl || ajaxurl,
					type: 'POST',
					data: {
						action: 'optibehavior_heatmap_orphan_purge_save',
						nonce: opti_behaviorSettings.dashboardNonce,
						days: days
					},
					success: function(response) {
						$opSaveBtn.prop('disabled', false);
						if (response && response.success && response.data) {
							$('#sc-orphan-purge-retention').val(parseInt(response.data.days, 10) || 0);
							showOptiNotice(S.orphanPurgeSaved || 'Archive retention setting saved.', 'success');
							$opStatus.text('');
							return;
						}
						var msg = (response && response.data && response.data.message) ? response.data.message : (S.orphanPurgeError || 'Could not save the archive retention setting. Please try again.');
						showOptiNotice(msg, 'error');
					},
					error: function(xhr, status, error) {
						$opSaveBtn.prop('disabled', false);
						showOptiNotice((S.ajaxError || 'AJAX error') + ': ' + error, 'error');
					}
				});
			});
		}

		// =========================================================
		// "Data Retention" master setting (Danger Zone). Saving only writes
		// the retention options — the daily cleanup crons pick them up on
		// their next run; nothing is scanned or deleted from this request.
		// =========================================================
		var $drSaveBtn = $('#opti-behavior-data-retention-save-btn');
		if ($drSaveBtn.length) {
			$drSaveBtn.on('click', function() {
				var days = parseInt($('#sc-data-retention-days').val(), 10);
				if (isNaN(days) || days < 0) {
					days = 0;
				}
				var insightsMonths = parseInt($('#sc-insights-prune-months').val(), 10);
				if (isNaN(insightsMonths) || insightsMonths < 0) {
					insightsMonths = 0;
				}
				// Tiered Retention (round 2) fields. Client-side clamp of the
				// files ≤ raw invariant mirrors the authoritative server-side
				// validation (Opti_Behavior_Retention_Policy::validate_tiers()).
				var filesDays = parseInt($('#sc-files-retention-days').val(), 10);
				if (isNaN(filesDays) || filesDays < 0) {
					filesDays = 0;
				}
				if (days > 0 && filesDays > days) {
					filesDays = days;
					$('#sc-files-retention-days').val(filesDays);
					showOptiNotice(S.filesRetentionClamped || 'Heavy-files retention cannot exceed the detailed-data window — value adjusted.', 'warning');
				}
				var spamDaily = $('#sc-spam-daily-enabled').is(':checked') ? 1 : 0;
				var aggMonths = parseInt($('#sc-aggregates-retention-months').val(), 10);
				if (isNaN(aggMonths) || aggMonths < 0) {
					aggMonths = 0;
				}
				var dbMaxMb = parseInt($('#sc-db-max-mb').val(), 10);
				if (isNaN(dbMaxMb) || dbMaxMb < 0) {
					dbMaxMb = 0;
				}
				var tableMaxMb = parseInt($('#sc-table-max-mb').val(), 10);
				if (isNaN(tableMaxMb) || tableMaxMb < 0) {
					tableMaxMb = 0;
				}
				var $drStatus = $('#opti-behavior-data-retention-status');
				$drSaveBtn.prop('disabled', true);
				$.ajax({
					url: opti_behaviorSettings.ajaxUrl || ajaxurl,
					type: 'POST',
					data: {
						action: 'optibehavior_data_retention_save',
						nonce: opti_behaviorSettings.dashboardNonce,
						days: days,
						insights_months: insightsMonths,
						spam_daily: spamDaily,
						files_days: filesDays,
						aggregates_months: aggMonths,
						db_max_mb: dbMaxMb,
						table_max_mb: tableMaxMb
					},
					success: function(response) {
						$drSaveBtn.prop('disabled', false);
						if (response && response.success && response.data) {
							$('#sc-data-retention-days').val(parseInt(response.data.days, 10) || 0);
							$('#sc-insights-prune-months').val(parseInt(response.data.insights_months, 10) || 0);
							if (typeof response.data.files_days !== 'undefined') {
								$('#sc-files-retention-days').val(parseInt(response.data.files_days, 10) || 0);
							}
							if (typeof response.data.spam_daily !== 'undefined') {
								$('#sc-spam-daily-enabled').prop('checked', !!parseInt(response.data.spam_daily, 10));
							}
							if (typeof response.data.db_max_mb !== 'undefined') {
								$('#sc-db-max-mb').val(parseInt(response.data.db_max_mb, 10) || 0);
							}
							if (typeof response.data.table_max_mb !== 'undefined') {
								$('#sc-table-max-mb').val(parseInt(response.data.table_max_mb, 10) || 0);
							}
							if (typeof response.data.aggregates_months !== 'undefined') {
								var savedAgg = parseInt(response.data.aggregates_months, 10) || 0;
								$('#sc-aggregates-retention-months').val(savedAgg);
								var $aggLabel = $('#sc-aggregates-retention-label');
								if ($aggLabel.length) {
									$aggLabel.text(savedAgg > 0 ? (S.aggregatesMonths || '%d months').replace('%d', savedAgg) : (S.aggregatesForever || 'Kept forever'));
								}
							}
							showOptiNotice(S.dataRetentionSaved || 'Data retention setting saved.', 'success');
							$drStatus.text('');
							return;
						}
						var msg = (response && response.data && response.data.message) ? response.data.message : (S.dataRetentionError || 'Could not save the data retention setting. Please try again.');
						showOptiNotice(msg, 'error');
					},
					error: function(xhr, status, error) {
						$drSaveBtn.prop('disabled', false);
						showOptiNotice((S.ajaxError || 'AJAX error') + ': ' + error, 'error');
					}
				});
			});
		}

		// Open modal when delete button is clicked (never with nothing checked:
		// the server reads a missing category list as "everything").
		$deleteBtn.on('click', function() {
			if ($categoryChecks.filter(':checked').length === 0) {
				return;
			}
			showDeleteModal();
		});

		// Close modal handlers
		$deleteModal.on('click', '.opti-behavior-modal-close, .opti-behavior-modal-cancel, .opti-behavior-modal-overlay', function(e) {
			if ($(e.target).is('.opti-behavior-modal-overlay') || $(e.target).is('.opti-behavior-modal-close') || $(e.target).is('.opti-behavior-modal-cancel')) {
				hideDeleteModal();
			}
		});

		// Done button after completion
		$deleteModal.on('click', '.opti-behavior-modal-done', function() {
			location.reload();
		});

		// Start deletion when confirm button is clicked
		$confirmBtn.on('click', function() {
			startDeletion();
		});

		// Select All / Deselect All toggle
		$toggleAllLink.on('click', function(e) {
			e.preventDefault();
			var allChecked = $categoryChecks.filter(':checked').length === $categoryChecks.length;
			$categoryChecks.prop('checked', !allChecked);
			updateDeleteButtonState();
		});

		// Update state whenever a category checkbox changes
		$categoryChecks.on('change', function() {
			updateDeleteButtonState();
		});

		/**
		 * Update delete button state based on checked categories
		 */
		function updateDeleteButtonState() {
			var checkedCount = $categoryChecks.filter(':checked').length;
			var allChecked = checkedCount === $categoryChecks.length;

			// Update toggle link text
			$toggleAllLink.text(allChecked ? (S.deselectAll || 'Deselect All') : (S.selectAll || 'Select All'));

			// Disable button when nothing is checked
			$deleteBtn.prop('disabled', checkedCount === 0);

			// Update button label while preserving the icon element
			var btnText = allChecked ? (S.deleteAllData || 'Delete All Analytics Data') : (S.deleteSelectedData || 'Delete Selected Data');
			$deleteBtn.contents().filter(function() {
				return this.nodeType === 3; // text nodes only
			}).last().replaceWith(document.createTextNode(' ' + btnText));

			updateSelectedSize();
		}

		// First paint: nothing checked, button off, "Selected: 0 B".
		if ($categoryChecks.length) {
			updateDeleteButtonState();
		}

		/**
		 * Show the delete modal
		 */
		function showDeleteModal() {
			var checkedCount = $categoryChecks.filter(':checked').length;
			var allChecked = checkedCount === $categoryChecks.length;

			// Populate modal category list with checked categories
			var $categoryList = $('#opti-behavior-delete-category-list');
			$categoryList.empty();
			$categoryChecks.filter(':checked').each(function() {
				var label = $(this).closest('label').find('.condition-label strong').text();
				$categoryList.append($('<li>').text(label));
			});

			// Update modal warning body text
			var warningText = allChecked
				? (S.warningDeleteAll || 'This will permanently delete ALL analytics data from your database. This action cannot be undone.')
				: (S.warningDeleteSelected || 'This will permanently delete the selected analytics data from your database. This action cannot be undone.');
			$('#opti-behavior-modal-warning-body').text(warningText);

			// Update confirm button text (preserve icon)
			var confirmText = allChecked ? (S.confirmDeleteAll || 'Yes, Delete All Data') : (S.confirmDeleteSelected || 'Yes, Delete Selected Data');
			$confirmBtn.contents().filter(function() {
				return this.nodeType === 3; // text nodes only
			}).last().replaceWith(document.createTextNode(' ' + confirmText));

			// Reset to confirm step
			$confirmStep.show();
			$progressStep.hide();
			$completeStep.hide();
			$deleteModal.fadeIn(200);
			// Reinitialize Lucide icons in modal
			if (typeof lucide !== 'undefined') {
				lucide.createIcons();
			}
		}

		/**
		 * Hide the delete modal
		 */
		function hideDeleteModal() {
			$deleteModal.fadeOut(200);
		}

		/**
		 * Start the deletion process
		 */
		function startDeletion() {
			// Collect checked category keys before starting AJAX loop
			selectedCategories = [];
			$categoryChecks.filter(':checked').each(function() {
				selectedCategories.push($(this).data('category'));
			});
			if (selectedCategories.length === 0) {
				hideDeleteModal();
				return;
			}

			// Show progress step
			$confirmStep.hide();
			$progressStep.show();
			$completeStep.hide();

			// Reset progress
			$('#opti-behavior-delete-progress-bar').css('width', '0%');
			$('#opti-behavior-delete-percent').text('0%');
			$('#opti-behavior-delete-status').text(S.initializing || 'Initializing...');

			// Start processing
			processDeleteStep(0);
		}

		/**
		 * Process deletion step by step
		 */
		function processDeleteStep(step) {
			$.ajax({
				url: opti_behaviorSettings.ajaxUrl || ajaxurl,
				type: 'POST',
				data: {
					action: 'optibehavior_delete_all_data',
					nonce: opti_behaviorSettings.deleteAllNonce,
					step: step,
					categories: selectedCategories
				},
				success: function(response) {
					if (response.success) {
						if (response.data.status === 'processing') {
							// Update progress
							$('#opti-behavior-delete-progress-bar').css('width', response.data.progress + '%');
							$('#opti-behavior-delete-percent').text(response.data.progress + '%');
							$('#opti-behavior-delete-status').text(response.data.message);

							// Process next step
							processDeleteStep(response.data.step);
						} else if (response.data.status === 'completed') {
							// Show completion
							deletionComplete(response.data.message);
						}
					} else {
						deletionError(response.data ? response.data.message : (S.unknownError || 'Unknown error'));
					}
				},
				error: function(xhr, status, error) {
					deletionError('AJAX error: ' + error);
				}
			});
		}

		/**
		 * Handle successful completion
		 */
		function deletionComplete(message) {
			$('#opti-behavior-delete-progress-bar').css('width', '100%');
			$('#opti-behavior-delete-percent').text('100%');
			$('#opti-behavior-delete-status').text(S.complete || 'Complete!');

			// Refresh storage size badges behind the modal (cache was invalidated server-side).
			loadDangerZoneSizes(true);

			setTimeout(function() {
				$progressStep.hide();
				$completeStep.show();
				$('#opti-behavior-delete-result').text(message || opti_behaviorSettings.strings.deleteComplete);
				// Reinitialize Lucide icons
				if (typeof lucide !== 'undefined') {
					lucide.createIcons();
				}
			}, 500);
		}

		/**
		 * Handle deletion error
		 */
		function deletionError(message) {
			hideDeleteModal();
			showOptiNotice((opti_behaviorSettings.strings.deleteError || 'Delete error') + ' ' + message, 'error');
		}

		// =========================================================
		// Delete Data by Date Range with Progress Modal
		// =========================================================

		var $rangeModal = $('#opti-behavior-delete-range-modal');
		var $rangeBtn = $('#opti-behavior-delete-range-btn');
		var $rangeConfirmBtn = $('#opti-behavior-confirm-range-delete-btn');
		var $rangeConfirmStep = $('#opti-behavior-range-confirm');
		var $rangeProgressStep = $('#opti-behavior-range-progress');
		var $rangeCompleteStep = $('#opti-behavior-range-complete');
		var $rangeStartInput = $('#opti-behavior-range-start');
		var $rangeEndInput = $('#opti-behavior-range-end');

		// Open modal when date range delete button is clicked
		$rangeBtn.on('click', function() {
			showRangeModal();
		});

		// Close modal handlers
		$rangeModal.on('click', '.opti-behavior-modal-close, .opti-behavior-modal-cancel, .opti-behavior-modal-overlay', function(e) {
			if ($(e.target).is('.opti-behavior-modal-overlay') || $(e.target).is('.opti-behavior-modal-close') || $(e.target).is('.opti-behavior-modal-cancel')) {
				hideRangeModal();
			}
		});

		// Done button after completion
		$rangeModal.on('click', '.opti-behavior-modal-done', function() {
			location.reload();
		});

		// Start deletion when confirm button is clicked
		$rangeConfirmBtn.on('click', function() {
			startRangeDeletion();
		});

		/**
		 * Show the date range delete modal
		 */
		function showRangeModal() {
			var startDate = $rangeStartInput.val();
			var endDate = $rangeEndInput.val();

			// Validate date range
			if (!startDate || !endDate) {
				showOptiNotice(opti_behaviorSettings.strings.invalidDateRange || 'Invalid date range', 'warning');
				return;
			}

			if (new Date(startDate) > new Date(endDate)) {
				showOptiNotice(opti_behaviorSettings.strings.invalidDateRange || 'Invalid date range', 'warning');
				return;
			}

			// Format dates for display
			var startFormatted = formatDate(startDate);
			var endFormatted = formatDate(endDate);

			$('#opti-behavior-range-display-start').text(startFormatted);
			$('#opti-behavior-range-display-end').text(endFormatted);

			// Reset to confirm step
			$rangeConfirmStep.show();
			$rangeProgressStep.hide();
			$rangeCompleteStep.hide();
			$rangeModal.fadeIn(200);

			// Reinitialize Lucide icons in modal
			if (typeof lucide !== 'undefined') {
				lucide.createIcons();
			}
		}

		/**
		 * Hide the date range modal
		 */
		function hideRangeModal() {
			$rangeModal.fadeOut(200);
		}

		/**
		 * Format date for display
		 */
		function formatDate(dateStr) {
			var date = new Date(dateStr);
			var options = { year: 'numeric', month: 'short', day: 'numeric' };
			return (typeof OptiBehaviorLocale === 'object' ? OptiBehaviorLocale.date(date, options) : new Date(date).toDateString());
		}

		/**
		 * Start the date range deletion process
		 */
		function startRangeDeletion() {
			// Show progress step
			$rangeConfirmStep.hide();
			$rangeProgressStep.show();
			$rangeCompleteStep.hide();

			// Reset progress
			$('#opti-behavior-range-progress-bar').css('width', '0%');
			$('#opti-behavior-range-percent').text('0%');
			$('#opti-behavior-range-status').text(S.initializing || 'Initializing...');

			// Start processing
			processRangeDeleteStep(0);
		}

		/**
		 * Process date range deletion step by step
		 */
		function processRangeDeleteStep(step) {
			var startDate = $rangeStartInput.val();
			var endDate = $rangeEndInput.val();

			$.ajax({
				url: opti_behaviorSettings.ajaxUrl || ajaxurl,
				type: 'POST',
				data: {
					action: 'optibehavior_delete_data_by_range',
					nonce: opti_behaviorSettings.deleteRangeNonce,
					step: step,
					start_date: startDate,
					end_date: endDate
				},
				success: function(response) {
					if (response.success) {
						if (response.data.status === 'processing') {
							// Update progress
							$('#opti-behavior-range-progress-bar').css('width', response.data.progress + '%');
							$('#opti-behavior-range-percent').text(response.data.progress + '%');
							$('#opti-behavior-range-status').text(response.data.message);

							// Process next step
							processRangeDeleteStep(response.data.step);
						} else if (response.data.status === 'completed') {
							// Show completion
							rangeDeletionComplete(response.data.message);
						}
					} else {
						rangeDeletionError(response.data ? response.data.message : (S.unknownError || 'Unknown error'));
					}
				},
				error: function(xhr, status, error) {
					rangeDeletionError('AJAX error: ' + error);
				}
			});
		}

		/**
		 * Handle successful date range deletion completion
		 */
		function rangeDeletionComplete(message) {
			$('#opti-behavior-range-progress-bar').css('width', '100%');
			$('#opti-behavior-range-percent').text('100%');
			$('#opti-behavior-range-status').text(S.complete || 'Complete!');

			setTimeout(function() {
				$rangeProgressStep.hide();
				$rangeCompleteStep.show();
				$('#opti-behavior-range-result').text(message);
				// Reinitialize Lucide icons
				if (typeof lucide !== 'undefined') {
					lucide.createIcons();
				}
			}, 500);
		}

		/**
		 * Handle date range deletion error
		 */
		function rangeDeletionError(message) {
			hideRangeModal();
			showOptiNotice((opti_behaviorSettings.strings.deleteError || 'Delete error') + ' ' + message, 'error');
		}

		// =========================================================
		// Smart Data Cleanup
		// =========================================================

		var $botCleanupBtn = $('#opti-behavior-bot-cleanup-btn');
		var $botModal = $('#opti-behavior-bot-cleanup-modal');
		var $smartPreviewBtn = $('#opti-behavior-smart-preview-btn');
		var $smartDeleteBtn = $('#opti-behavior-smart-delete-btn');
		var $smartModal = $('#opti-behavior-smart-cleanup-modal');
		var $saveConditionsBtn = $('#opti-behavior-save-conditions-btn');
		var $saveScheduleBtn = $('#opti-behavior-save-schedule-btn');
		var lastSmartPreview = null;

		// Enable/disable condition inputs based on checkbox state
		$('.condition-check').on('change', function() {
			var $row = $(this).closest('.condition-row');
			var isChecked = $(this).is(':checked');
			$row.find('.condition-input').prop('disabled', !isChecked);
			resetSmartPreview();
		});

		$('.condition-input, #sc-delete-orphans').on('input change', function() {
			resetSmartPreview();
		});

		// Auto-cleanup toggle
		$('#sc-auto-enabled').on('change', function() {
			var enabled = $(this).is(':checked');
			$('#sc-frequency-group, #sc-schedule-limits-group').css({
				'opacity': enabled ? 1 : 0.5,
				'pointer-events': enabled ? 'auto' : 'none'
			});
		});

		/**
		 * Collect active conditions from the form
		 */
		function collectConditions() {
			var conditions = {};

			$('.condition-check:checked').each(function() {
				var conditionKey = $(this).data('condition');
				if (!conditionKey) return;

				switch (conditionKey) {
					case 'older_than_days':
						conditions.older_than_days = parseInt($('#sc-older-than-days').val()) || 0;
						break;
					case 'inactive_visitor_days':
						conditions.inactive_visitor_days = parseInt($('#sc-inactive-days').val()) || 0;
						break;
					case 'min_duration':
						conditions.min_duration = parseInt($('#sc-min-duration').val()) || 0;
						conditions.min_duration_age_days = parseInt($('#sc-min-duration-age').val()) || 0;
						break;
					case 'max_duration':
						conditions.max_duration = parseInt($('#sc-max-duration').val()) || 0;
						conditions.max_duration_age_days = parseInt($('#sc-max-duration-age').val()) || 0;
						break;
					case 'min_events':
						conditions.min_events = parseInt($('#sc-min-events').val()) || 0;
						conditions.min_events_age_days = parseInt($('#sc-min-events-age').val()) || 0;
						break;
					case 'max_events':
						conditions.max_events = parseInt($('#sc-max-events').val()) || 0;
						break;
					case 'min_page_views':
						conditions.min_page_views = parseInt($('#sc-min-pageviews').val()) || 0;
						break;
					case 'bounce_only':
						conditions.bounce_only = true;
						conditions.bounce_age_days = parseInt($('#sc-bounce-age').val()) || 0;
						break;
					case 'include_spam_traffic':
						conditions.include_spam_traffic = true;
						// Back-compat alias for saved settings created before the
						// canonical spam-traffic condition key existed.
						conditions.include_bots = true;
						break;
					case 'single_visit_only':
						conditions.single_visit_only = true;
						conditions.single_visit_age_days = parseInt($('#sc-single-visit-age').val()) || 0;
						break;
				}
			});

			// Add orphaned visitors option
			conditions.delete_orphaned_visitors = $('#sc-delete-orphans').is(':checked');

			return conditions;
		}

		/**
		 * Collect scheduled cleanup settings from the form.
		 */
		function collectAutoCleanupSettings() {
			return {
				enabled: $('#sc-auto-enabled').is(':checked'),
				frequency: $('#sc-auto-frequency').val(),
				conditions: collectConditions(),
				delete_orphaned_visitors: $('#sc-delete-orphans').is(':checked'),
				max_rows_per_run: parseInt($('#sc-max-rows-per-run').val(), 10) || 50000,
				optimize_after_cleanup: $('#sc-schedule-optimize-after-cleanup').is(':checked'),
				recalculate_spam_before_cleanup: $('#sc-recalculate-spam-before-cleanup').is(':checked'),
				// Daily heatmap sync auto-repair toggle (separate option server-side, default ON).
				auto_repair_heatmap_sync: $('#sc-auto-repair-heatmap-sync').is(':checked')
			};
		}

		/**
		 * Check if any condition is selected
		 */
		function hasActiveConditions() {
			return $('.condition-check:checked').length > 0;
		}

		/**
		 * Escape a value before writing AJAX data into HTML.
		 */
		function escapeHtml(value) {
			// OPT-4319: quotes escaped too (safe inside attributes as well as text).
			return $('<div>').text(value === null || typeof value === 'undefined' ? '' : String(value)).html()
				.replace(/"/g, '&quot;').replace(/'/g, '&#039;');
		}

		/**
		 * Format a number with the browser locale.
		 */
		function formatNumber(value) {
			var number = parseInt(value, 10);
			if (isNaN(number)) {
				number = 0;
			}
			return (typeof OptiBehaviorLocale === 'object' ? OptiBehaviorLocale.number(number) : String(number));
		}

		/**
		 * Format bytes for compact preview and result summaries.
		 */
		function formatBytes(bytes) {
			var value = parseInt(bytes, 10) || 0;
			if (value <= 0) {
				return '0 B';
			}
			var units = ['B', 'KB', 'MB', 'GB', 'TB'];
			var index = 0;
			while (value >= 1024 && index < units.length - 1) {
				value = value / 1024;
				index++;
			}
			return (index === 0 ? value : value.toFixed(value >= 10 ? 1 : 2)) + ' ' + units[index];
		}

		/**
		 * Render rows-by-table as an HTML table.
		 */
		function renderRowsByTable(rowsByTable) {
			var rows = [];
			$.each(rowsByTable || {}, function(tableName, rowCount) {
				rowCount = parseInt(rowCount, 10) || 0;
				if (rowCount > 0) {
					rows.push('<tr><td><code>' + escapeHtml(tableName) + '</code></td><td>' + formatNumber(rowCount) + '</td></tr>');
				}
			});

			if (!rows.length) {
				return '<p class="smart-cleanup-empty">' + (S.noTableRows || 'No table rows are currently matched.') + '</p>';
			}

			return '<table class="widefat striped smart-cleanup-impact-table"><thead><tr><th>' + (S.tableHeader || 'Table') + '</th><th>' + (S.rowsHeader || 'Rows') + '</th></tr></thead><tbody>' + rows.join('') + '</tbody></table>';
		}

		/**
		 * Render traffic breakdown summary.
		 */
		function renderTrafficBreakdown(trafficBreakdown) {
			var items = [];
			$.each(trafficBreakdown || {}, function(trafficType, count) {
				items.push('<li><strong>' + escapeHtml(trafficType || 'unknown') + ':</strong> ' + formatNumber(count) + '</li>');
			});

			return items.length ? '<ul class="smart-cleanup-traffic-list">' + items.join('') + '</ul>' : '<p class="smart-cleanup-empty">' + (S.noMatchingTraffic || 'No matching traffic types.') + '</p>';
		}

		/**
		 * Render per-condition (OR rule) match counts.
		 */
		function renderConditionMatches(conditionMatches) {
			var rows = [];
			$.each(conditionMatches || {}, function(label, count) {
				rows.push('<tr><td>' + escapeHtml(label) + '</td><td>' + formatNumber(count) + '</td></tr>');
			});

			if (!rows.length) {
				return '';
			}

			return '<details open><summary>' + (S.conditionMatches || 'Matches per condition (OR rules)') + '</summary>'
				+ '<table class="widefat striped smart-cleanup-impact-table"><thead><tr><th>' + (S.conditionHeader || 'Condition') + '</th><th>' + (S.sessionsHeader || 'Sessions') + '</th></tr></thead><tbody>' + rows.join('') + '</tbody></table>'
				+ '<p class="smart-cleanup-empty">' + (S.conditionMatchesNote || 'Each condition is an independent OR rule; a session matching several conditions is counted in each row, so the sum can exceed the total.') + '</p>'
				+ '</details>';
		}

		/**
		 * Render warning list.
		 */
		function renderWarnings(warnings) {
			if (!warnings || !warnings.length) {
				return '';
			}

			var items = warnings.map(function(warning) {
				return '<li>' + escapeHtml(warning) + '</li>';
			});

			return '<div class="ob-smart-cleanup-cautions"><ul>' + items.join('') + '</ul></div>';
		}

		/**
		 * Build enhanced Smart Cleanup preview details markup.
		 */
		function renderSmartPreviewDetailsHtml(data) {
			var optimizationCandidates = data.optimization_candidates || [];
			var optimizationText = optimizationCandidates.length ? (S.affectedTables || '%d affected table(s)').replace('%d', formatNumber(optimizationCandidates.length)) : (S.noneCurrentlyFlagged || 'None currently flagged');
			return ''
				+ '<div class="smart-cleanup-impact-card">'
				+ '<h5>' + (S.previewImpact || 'Preview impact') + '</h5>'
				+ '<div class="smart-cleanup-impact-grid">'
				+ '<span><strong>' + (S.sessions || 'Sessions:') + '</strong> ' + formatNumber(data.sessions || data.count || 0) + '</span>'
				+ '<span><strong>' + (S.recordingFiles || 'Recording files:') + '</strong> ' + formatNumber(data.recording_files || 0) + '</span>'
				+ '<span><strong>' + (S.orphanVisitorEstimate || 'Orphan visitor estimate:') + '</strong> ' + formatNumber(data.orphaned_visitors || 0) + '</span>'
				+ '<span><strong>' + (S.approxAffectedBytes || 'Approx. affected bytes:') + '</strong> ' + formatBytes(data.estimated_bytes || 0) + '</span>'
				+ '<span><strong>' + (S.optimizationCandidates || 'Optimization candidates:') + '</strong> ' + escapeHtml(optimizationText) + '</span>'
				+ '</div>'
				+ renderConditionMatches(data.condition_matches)
				+ '<details open><summary>' + (S.trafficBreakdown || 'Traffic breakdown') + '</summary>' + renderTrafficBreakdown(data.traffic_breakdown) + '</details>'
				+ '<details><summary>' + (S.rowsByTable || 'Rows by table') + '</summary>' + renderRowsByTable(data.rows_by_table) + '</details>'
				+ renderWarnings(data.warnings)
				+ '</div>';
		}

		/**
		 * Render enhanced Smart Cleanup preview details.
		 */
		function renderSmartPreviewDetails(data) {
			var $details = $('#opti-behavior-smart-preview-details');

			$details
				.html(renderSmartPreviewDetailsHtml(data))
				.removeAttr('hidden')
				.attr('aria-hidden', 'false')
				.addClass('is-visible')
				.css({
					display: 'block',
					visibility: 'visible',
					opacity: 1,
					height: 'auto'
				});

			return isSmartPreviewDetailsVisible();
		}

		/**
		 * Check whether the destructive preview details are actually visible.
		 */
		function isSmartPreviewDetailsVisible() {
			var element = document.getElementById('opti-behavior-smart-preview-details');
			var rect;
			var styles;

			if (!element || !element.innerHTML.trim()) {
				return false;
			}

			styles = window.getComputedStyle(element);
			rect = element.getBoundingClientRect();

			return styles.display !== 'none'
				&& styles.visibility !== 'hidden'
				&& parseFloat(styles.opacity || '1') > 0
				&& rect.width > 0
				&& rect.height > 0;
		}

		/**
		 * Render enhanced execution result details.
		 */
		function renderSmartExecutionDetails(data) {
			var optimizedTables = data.optimized_tables || [];
			var html = ''
				+ '<div class="smart-cleanup-result-card">'
				+ '<div class="smart-cleanup-impact-grid">'
				+ '<span><strong>' + (S.filesDeleted || 'Files deleted:') + '</strong> ' + formatNumber(data.files_deleted || 0) + '</span>'
				+ '<span><strong>' + (S.orphanVisitorsDeleted || 'Orphan visitors deleted:') + '</strong> ' + formatNumber(data.orphaned_visitors_deleted || 0) + '</span>'
				+ '<span><strong>' + (S.optimizedTables || 'Optimized tables:') + '</strong> ' + formatNumber(optimizedTables.length) + '</span>'
				+ '<span><strong>' + (S.approxAffectedBytes || 'Approx. affected bytes:') + '</strong> ' + formatBytes(data.estimated_bytes_reclaimed || 0) + '</span>'
				+ '</div>'
				+ '<details><summary>' + (S.rowsDeletedByTable || 'Rows deleted by table') + '</summary>' + renderRowsByTable(data.rows_deleted_by_table || data.rows_by_table) + '</details>'
				+ renderWarnings(data.warnings)
				+ '</div>';

			$('#opti-behavior-smart-result-details').html(html);
		}

		/**
		 * Reset preview state any time conditions change.
		 */
		function resetSmartPreview() {
			lastSmartPreview = null;
			$('#opti-behavior-preview-count').hide().text('');
			$('#opti-behavior-smart-preview-details')
				.removeClass('is-visible')
				.attr('aria-hidden', 'true')
				.css({
					display: 'none',
					visibility: '',
					opacity: '',
					height: ''
				})
				.empty();
			$smartDeleteBtn.prop('disabled', true);
		}

		// ---- Save Conditions ----
		$saveConditionsBtn.on('click', function() {
			var $btn = $(this);
			$btn.prop('disabled', true).find('.btn-text').text(S.saving || 'Saving...');

			var settings = collectAutoCleanupSettings();

			$.ajax({
				url: opti_behaviorSettings.ajaxUrl || ajaxurl,
				type: 'POST',
				data: {
					action: 'optibehavior_save_auto_cleanup',
					nonce: opti_behaviorSettings.smartCleanupNonce,
					settings: settings
				},
				success: function(response) {
					$btn.prop('disabled', false).find('.btn-text').text(S.saveConditions || 'Save Conditions');
					if (typeof lucide !== 'undefined') { lucide.createIcons(); }
					if (response.success) {
						var $notice = $('<div class="notice notice-success is-dismissible" style="position:fixed;top:40px;right:20px;z-index:99999;padding:10px 15px;border-left:4px solid #46b450;background:#fff;box-shadow:0 2px 8px rgba(0,0,0,0.15);"><p>' + (response.data.message || (S.conditionsSaved || 'Conditions saved successfully.')) + '</p></div>');
						$('body').append($notice);
						setTimeout(function() { $notice.fadeOut(300, function() { $(this).remove(); }); }, 3000);
					} else {
						showOptiNotice(response.data ? response.data.message : (S.errorSavingConditions || 'Error saving conditions'), 'error');
					}
				},
				error: function() {
					$btn.prop('disabled', false).find('.btn-text').text(S.saveConditions || 'Save Conditions');
					if (typeof lucide !== 'undefined') { lucide.createIcons(); }
					showOptiNotice(S.ajaxError || 'AJAX error', 'error');
				}
			});
		});

		// ---- Preview ----
		$smartPreviewBtn.on('click', function() {
			if (!hasActiveConditions()) {
				showOptiNotice(S.noConditions || 'Please select at least one condition.', 'warning');
				return;
			}

			var $btn = $(this);
			var $countSpan = $('#opti-behavior-preview-count');
			resetSmartPreview();
			$btn.prop('disabled', true).find('.btn-text').text(S.previewing || 'Checking...');

			$.ajax({
				url: opti_behaviorSettings.ajaxUrl || ajaxurl,
				type: 'POST',
				data: {
					action: 'optibehavior_smart_cleanup_preview',
					nonce: opti_behaviorSettings.smartCleanupNonce,
					conditions: collectConditions()
				},
				success: function(response) {
					$btn.prop('disabled', false).find('.btn-text').text(S.preview || 'Preview');
					if (response.success) {
						lastSmartPreview = response.data || {};
						var sessionCount = parseInt(lastSmartPreview.count || lastSmartPreview.sessions || 0, 10) || 0;
						$countSpan.text('(' + formatNumber(sessionCount) + ' sessions)').show();
						var previewVisible = renderSmartPreviewDetails(lastSmartPreview);
						$smartDeleteBtn.prop('disabled', sessionCount === 0 || !previewVisible);
						if (sessionCount > 0 && !previewVisible) {
							showOptiNotice(S.previewDetailsHidden || 'Preview impact details could not be displayed, so deletion remains disabled.', 'error');
						}
					} else {
						lastSmartPreview = null;
						$smartDeleteBtn.prop('disabled', true);
						showOptiNotice(response.data ? response.data.message : (S.errorGeneric || 'Error'), 'error');
					}
				},
				error: function() {
					$btn.prop('disabled', false).find('.btn-text').text(S.preview || 'Preview');
					lastSmartPreview = null;
					$smartDeleteBtn.prop('disabled', true);
					showOptiNotice(S.ajaxError || 'AJAX error', 'error');
				}
			});
		});

		// ---- Smart Cleanup Delete ----
		$smartDeleteBtn.on('click', function() {
			if (!lastSmartPreview) {
				showOptiNotice(S.previewRequired || 'Please run a valid preview before deleting.', 'warning');
				$smartDeleteBtn.prop('disabled', true);
				return;
			}

			$('#opti-behavior-smart-preview-summary').text(
				$('#opti-behavior-preview-count').text()
			);
			$('#opti-behavior-smart-preview-summary-details').html(renderSmartPreviewDetailsHtml(lastSmartPreview));
			$('#opti-behavior-smart-confirm').show();
			$('#opti-behavior-smart-progress').hide();
			$('#opti-behavior-smart-complete').hide();
			$smartModal.fadeIn(200);
			if (typeof lucide !== 'undefined') { lucide.createIcons(); }
		});

		// Smart modal close
		$smartModal.on('click', '.opti-behavior-modal-close, .opti-behavior-modal-cancel, .opti-behavior-modal-overlay', function(e) {
			if ($(e.target).is('.opti-behavior-modal-overlay, .opti-behavior-modal-close, .opti-behavior-modal-cancel')) {
				$smartModal.fadeOut(200);
			}
		});
		$smartModal.on('click', '.opti-behavior-modal-done', function() { location.reload(); });

		// Confirm smart cleanup
		$('#opti-behavior-confirm-smart-cleanup-btn').on('click', function() {
			$('#opti-behavior-smart-confirm').hide();
			$('#opti-behavior-smart-progress').show();
			$('#opti-behavior-smart-progress-bar').css('width', '0%');
			$('#opti-behavior-smart-percent').text('0%');
			$('#opti-behavior-smart-status').text(S.initializing || 'Initializing...');
			processSmartCleanupStep(0);
		});

		function processSmartCleanupStep(step) {
			$.ajax({
				url: opti_behaviorSettings.ajaxUrl || ajaxurl,
				type: 'POST',
				data: {
					action: 'optibehavior_smart_cleanup_execute',
					nonce: opti_behaviorSettings.smartCleanupNonce,
					conditions: collectConditions(),
					optimize_after_cleanup: $('#sc-optimize-after-cleanup').is(':checked'),
					step: step
				},
				success: function(response) {
					if (response.success) {
						if (response.data.status === 'processing') {
							$('#opti-behavior-smart-progress-bar').css('width', response.data.progress + '%');
							$('#opti-behavior-smart-percent').text(response.data.progress + '%');
							$('#opti-behavior-smart-status').text(response.data.message);
							processSmartCleanupStep(response.data.step);
						} else if (response.data.status === 'completed') {
							$('#opti-behavior-smart-progress-bar').css('width', '100%');
							$('#opti-behavior-smart-percent').text('100%');
							setTimeout(function() {
								$('#opti-behavior-smart-progress').hide();
								$('#opti-behavior-smart-complete').show();
								$('#opti-behavior-smart-result').text(
									(S.sessionsDeleted || '%d sessions deleted successfully.').replace('%d', response.data.deleted || 0)
								);
								renderSmartExecutionDetails(response.data);
								if (typeof lucide !== 'undefined') { lucide.createIcons(); }
							}, 500);
						}
					} else {
						$smartModal.fadeOut(200);
						showOptiNotice(response.data ? response.data.message : (S.errorGeneric || 'Error'), 'error');
					}
				},
				error: function(xhr, status, error) {
					$smartModal.fadeOut(200);
					showOptiNotice((S.ajaxError || 'AJAX error') + ': ' + error, 'error');
				}
			});
		}

		// ---- Bot Cleanup ----
		$botCleanupBtn.on('click', function() {
			$('#opti-behavior-bot-confirm').show();
			$('#opti-behavior-bot-progress').hide();
			$('#opti-behavior-bot-complete').hide();
			$botModal.fadeIn(200);
			if (typeof lucide !== 'undefined') { lucide.createIcons(); }
		});

		// Bot modal close
		$botModal.on('click', '.opti-behavior-modal-close, .opti-behavior-modal-cancel, .opti-behavior-modal-overlay', function(e) {
			if ($(e.target).is('.opti-behavior-modal-overlay, .opti-behavior-modal-close, .opti-behavior-modal-cancel')) {
				$botModal.fadeOut(200);
			}
		});
		$botModal.on('click', '.opti-behavior-modal-done', function() { location.reload(); });

		// Confirm bot cleanup
		$('#opti-behavior-confirm-bot-cleanup-btn').on('click', function() {
			$('#opti-behavior-bot-confirm').hide();
			$('#opti-behavior-bot-progress').show();
			$('#opti-behavior-bot-progress-bar').css('width', '0%');
			$('#opti-behavior-bot-percent').text('0%');
			$('#opti-behavior-bot-status').text(S.initializing || 'Initializing...');
			processBotCleanupStep(0);
		});

		function processBotCleanupStep(step) {
			$.ajax({
				url: opti_behaviorSettings.ajaxUrl || ajaxurl,
				type: 'POST',
				data: {
					action: 'optibehavior_bot_cleanup',
					nonce: opti_behaviorSettings.smartCleanupNonce,
					step: step
				},
				success: function(response) {
					if (response.success) {
						if (response.data.status === 'processing') {
							$('#opti-behavior-bot-progress-bar').css('width', response.data.progress + '%');
							$('#opti-behavior-bot-percent').text(response.data.progress + '%');
							$('#opti-behavior-bot-status').text(response.data.message);
							processBotCleanupStep(response.data.step);
						} else if (response.data.status === 'completed') {
							$('#opti-behavior-bot-progress-bar').css('width', '100%');
							$('#opti-behavior-bot-percent').text('100%');
							setTimeout(function() {
								$('#opti-behavior-bot-progress').hide();
								$('#opti-behavior-bot-complete').show();
								$('#opti-behavior-bot-result').text(
									(S.botSessionsCleaned || '%d bot/spam sessions cleaned successfully.').replace('%d', response.data.deleted || 0)
								);
								if (typeof lucide !== 'undefined') { lucide.createIcons(); }
							}, 500);
						}
					} else {
						$botModal.fadeOut(200);
						showOptiNotice(response.data ? response.data.message : (S.errorGeneric || 'Error'), 'error');
					}
				},
				error: function(xhr, status, error) {
					$botModal.fadeOut(200);
					showOptiNotice((S.ajaxError || 'AJAX error') + ': ' + error, 'error');
				}
			});
		}

		// ---- Save Schedule ----
		$saveScheduleBtn.on('click', function() {
			var $btn = $(this);
			$btn.prop('disabled', true).text(S.saving || 'Saving...');

			var settings = collectAutoCleanupSettings();

			$.ajax({
				url: opti_behaviorSettings.ajaxUrl || ajaxurl,
				type: 'POST',
				data: {
					action: 'optibehavior_save_auto_cleanup',
					nonce: opti_behaviorSettings.smartCleanupNonce,
					settings: settings
				},
				success: function(response) {
					$btn.prop('disabled', false).html('<span class="btn-icon"><i data-lucide="save"></i></span> ' + (S.saveSchedule || 'Save Schedule'));
					if (typeof lucide !== 'undefined') { lucide.createIcons(); }
					if (response.success) {
						// Show a brief success notification
						var $notice = $('<div class="notice notice-success is-dismissible" style="position:fixed;top:40px;right:20px;z-index:99999;padding:10px 15px;"><p>' + response.data.message + '</p></div>');
						$('body').append($notice);
						setTimeout(function() { $notice.fadeOut(300, function() { $(this).remove(); }); }, 3000);
					} else {
						showOptiNotice(response.data ? response.data.message : (S.errorSavingSettings || 'Error saving settings'), 'error');
					}
				},
				error: function() {
					$btn.prop('disabled', false).html('<span class="btn-icon"><i data-lucide="save"></i></span> ' + (S.saveSchedule || 'Save Schedule'));
					if (typeof lucide !== 'undefined') { lucide.createIcons(); }
					showOptiNotice(S.ajaxError || 'AJAX error', 'error');
				}
			});
		});

		// ---- Auto-repair heatmap sync toggle (Repair & Archive card) ----
		// Relocated from the Auto Schedule tab (round 3). Saves immediately on
		// change through the SAME schedule-save AJAX path/option wiring; the
		// full current form state is sent so no other setting is reset.
		$('#sc-auto-repair-heatmap-sync').on('change', function() {
			var $toggle = $(this);
			$toggle.prop('disabled', true);
			$.ajax({
				url: opti_behaviorSettings.ajaxUrl || ajaxurl,
				type: 'POST',
				data: {
					action: 'optibehavior_save_auto_cleanup',
					nonce: opti_behaviorSettings.smartCleanupNonce,
					settings: collectAutoCleanupSettings()
				},
				success: function(response) {
					$toggle.prop('disabled', false);
					if (response && response.success) {
						showOptiNotice(S.autoRepairSaved || 'Auto-repair setting saved.', 'success');
					} else {
						// Revert the visual state so the UI never shows an unsaved value.
						$toggle.prop('checked', !$toggle.is(':checked'));
						showOptiNotice(response && response.data && response.data.message ? response.data.message : (S.errorSavingSettings || 'Error saving settings'), 'error');
					}
				},
				error: function(xhr, status, error) {
					$toggle.prop('disabled', false);
					$toggle.prop('checked', !$toggle.is(':checked'));
					showOptiNotice((S.ajaxError || 'AJAX error') + ': ' + error, 'error');
				}
			});
		});

		// ---- Conditional rule ↔ retention tier redundancy notice (round 3) ----
		// Non-blocking: when the deprecated "Sessions older than X days" rule is
		// active it always overlaps the detailed-data retention tier (which runs
		// automatically every day), so surface a small informational notice.
		function updateConditionalRedundancyNotice() {
			var $notice = $('#sc-conditional-redundancy-notice');
			if (!$notice.length) {
				return;
			}
			var rawDays = parseInt($('#sc-data-retention-days').val(), 10) || 0;
			var message = '';
			var $olderCheck = $('.condition-check[data-condition="older_than_days"]');
			if (rawDays > 0 && $olderCheck.length && $olderCheck.is(':checked')) {
				var olderDays = parseInt($('#sc-older-than-days').val(), 10) || 0;
				if (olderDays > 0) {
					message = (S.olderThanRedundant || 'Note: the "Sessions older than %1$s days" rule overlaps the Data Retention detailed-data window (%2$s days), which already runs automatically every day — consider removing this rule and relying on the Data Retention tier instead.')
						.replace('%1$s', olderDays)
						.replace('%2$s', rawDays);
				}
			}
			if (message) {
				$notice.text(message).show();
			} else {
				$notice.hide().text('');
			}
		}
		$(document).on('change input', '.condition-check[data-condition="older_than_days"], #sc-older-than-days, #sc-data-retention-days', updateConditionalRedundancyNotice);
		updateConditionalRedundancyNotice();

		// Danger Zone sub-tabs
		$('.danger-zone-tab').on('click', function() {
			var tab = $(this).data('danger-tab');
			$('.danger-zone-tab').removeClass('active');
			$(this).addClass('active');
			$('.danger-tab-panel').removeClass('active');
			$('.danger-tab-panel[data-danger-tab="' + tab + '"]').addClass('active');
			if (typeof lucide !== 'undefined') { lucide.createIcons(); }
		});

	});

	// Privacy mode toggle — show/hide Consent Banner Configuration card
	(function() {
		function obToggleConsentCard() {
			var selected = document.querySelector('input[name="privacy_mode"]:checked');
			var card = document.querySelector('.ob-consent-card');
			if (!card) { return; }
			if (selected && selected.value === 'full') {
				card.classList.remove('ob-consent-card--hidden');
			} else {
				card.classList.add('ob-consent-card--hidden');
			}
		}
		var privacyRadios = document.querySelectorAll('input[name="privacy_mode"]');
		privacyRadios.forEach(function(r) {
			r.addEventListener('change', obToggleConsentCard);
		});

		// Update hex label when color picker changes
		var colorPickers = document.querySelectorAll('.ob-color-picker-item input[type="color"]');
		colorPickers.forEach(function(picker) {
			picker.addEventListener('input', function() {
				var hexSpan = picker.parentElement.querySelector('.ob-color-hex');
				if (hexSpan) { hexSpan.textContent = picker.value; }
			});
		});

		// Copy-to-clipboard for shortcode boxes ([opti_behavior_cookie_settings]).
		document.querySelectorAll('[data-ob-copy-target]').forEach(function(btn) {
			btn.addEventListener('click', function() {
				var source = document.getElementById(btn.getAttribute('data-ob-copy-target'));
				if (!source) { return; }
				var text = source.textContent;
				var original = btn.textContent;
				var done = function() {
					btn.textContent = btn.getAttribute('data-ob-copied-label') || original;
					setTimeout(function() { btn.textContent = original; }, 1800);
				};
				if (navigator.clipboard && navigator.clipboard.writeText) {
					navigator.clipboard.writeText(text).then(done, function() {});
					return;
				}
				// Non-secure context (http): fall back to a selection-based copy.
				var range = document.createRange();
				range.selectNodeContents(source);
				var selection = window.getSelection();
				selection.removeAllRanges();
				selection.addRange(range);
				try { if (document.execCommand('copy')) { done(); } } catch (e) { /* leave the text selected */ }
			});
		});
	}());

	// =========================================================
	// Storage Stats tab — async progressive loading
	// The PHP renders only a static shell (skeletons); this module
	// fetches table sizes + file stats in parallel, then loads
	// exact row counts in sequential batches so slow COUNT(*)
	// queries never block the page.
	// =========================================================
	jQuery(function($) {
		var $root = $('#ob-storage-stats');
		if (!$root.length || typeof opti_behaviorSettings === 'undefined' || !opti_behaviorSettings.storageStatsNonce) {
			return;
		}

		var COUNT_BATCH_SIZE = 5;
		var TABLES_TIMEOUT_MS = 30000; // OPT-2526: same limit as the Traffic widgets (OB-18)
		var tablesRequestId = 0;       // only the latest tables request may paint
		var $tablesBody = $('#ob-storage-tables-body');
		// OPT-3712 point 4: folded list of the tables, built only when opened.
		var $tablesFold = $('#ob-storage-tables-fold');
		var pendingTablesHtml = null;
		var pendingTablesSuffixes = null;
		var countsDone = false;
		var exactRows = {};   // suffix -> exact count (raw)
		var estimateRows = {}; // suffix -> estimate (raw)

		function escapeHtml(text) {
			return String(text === undefined || text === null ? '' : text)
				.replace(/&/g, '&amp;')
				.replace(/</g, '&lt;')
				.replace(/>/g, '&gt;')
				.replace(/"/g, '&quot;')
				.replace(/'/g, '&#039;');
		}

		function refreshIcons() {
			if (typeof lucide !== 'undefined') { lucide.createIcons(); }
		}

		function setStat(name, value) {
			$root.find('[data-stat="' + name + '"]').removeClass('ob-skeleton').text(value);
		}

		function setFileStat(name, value) {
			$root.find('[data-file-stat="' + name + '"]').removeClass('ob-skeleton').text(value);
		}

		/** timeoutMs: optional; 0 / absent = no limit (counts + file scan keep theirs). */
		function ajaxRequest(action, data, timeoutMs) {
			var options = {
				url: opti_behaviorSettings.ajaxUrl || ajaxurl,
				type: 'POST',
				data: $.extend({
					action: action,
					nonce: opti_behaviorSettings.storageStatsNonce
				}, data || {})
			};
			if (timeoutMs > 0) { options.timeout = timeoutMs; }
			return $.ajax(options);
		}

		function skeletonRowsHtml(count) {
			var row = '<tr class="ob-skeleton-row">'
				+ '<td class="storage-table-name"><span class="ob-skeleton ob-skeleton-line ob-skeleton-wide"></span></td>'
				+ '<td class="storage-table-rows"><span class="ob-skeleton ob-skeleton-line"></span></td>'
				+ '<td class="storage-table-data"><span class="ob-skeleton ob-skeleton-line"></span></td>'
				+ '<td class="storage-table-index"><span class="ob-skeleton ob-skeleton-line"></span></td>'
				+ '<td class="storage-table-total"><span class="ob-skeleton ob-skeleton-line"></span></td>'
				+ '<td class="storage-table-bar"><span class="ob-skeleton ob-skeleton-line"></span></td>'
				+ '</tr>';
			return new Array((count || 6) + 1).join(row);
		}

		function errorRowHtml(isTimeout) {
			var message = isTimeout
				? (S.storageTimeout || 'This block took too long to load.')
				: (S.storageLoadFailed || 'Could not load storage data.');
			return '<tr class="ob-storage-error-row"><td colspan="6">'
				+ '<div class="ob-storage-error">'
				+ '<i data-lucide="alert-circle"></i>'
				+ '<span>' + escapeHtml(message) + '</span>'
				+ '<button type="button" class="button ob-storage-retry" data-retry="tables">' + escapeHtml(S.storageRetry || 'Retry') + '</button>'
				+ '</div>'
				+ '</td></tr>';
		}

		/**
		 * Build one table row. Row count starts as the information_schema
		 * estimate marked with "≈" + spinner; the exact count patches it later.
		 */
		function buildTableRow(table, maxSize) {
			var pct = maxSize > 0 ? (table.total_size / maxSize) * 100 : 0;
			var barClass = pct > 75 ? 'high' : (pct > 40 ? 'medium' : 'low');
			var approx = escapeHtml(S.storageApprox || '≈');

			return '<tr data-table-suffix="' + escapeHtml(table.suffix) + '">'
				+ '<td class="storage-table-name">'
				+ '<div class="table-name-wrapper">'
				+ '<i data-lucide="' + escapeHtml(table.icon) + '" class="table-icon"></i>'
				+ '<div class="table-name-text">'
				+ '<span class="table-friendly-name">' + escapeHtml(table.friendly_name) + '</span>'
				+ '<span class="table-technical-name">' + escapeHtml(table.table_name) + '</span>'
				+ '</div>'
				+ '</div>'
				+ '</td>'
				+ '<td class="storage-table-rows">'
				+ '<span class="ob-count-approx">' + approx + ' ' + escapeHtml(table.rows_estimate_fmt) + '</span>'
				+ '<span class="ob-count-spinner" aria-hidden="true"></span>'
				+ '</td>'
				+ '<td class="storage-table-data">' + escapeHtml(table.data_size_fmt) + '</td>'
				+ '<td class="storage-table-index">' + escapeHtml(table.index_size_fmt) + '</td>'
				+ '<td class="storage-table-total"><strong>' + escapeHtml(table.total_size_fmt) + '</strong></td>'
				+ '<td class="storage-table-bar">'
				+ '<div class="storage-bar-wrapper">'
				+ '<div class="storage-bar storage-bar-' + barClass + '" style="width: ' + Math.max(2, pct) + '%;"></div>'
				+ '</div>'
				+ '</td>'
				+ '</tr>';
		}

		/** Patch the Total Records card: exact where known, estimate otherwise. */
		function updateRecordsTotal() {
			var total = 0;
			var allExact = true;
			$.each(estimateRows, function(suffix, estimate) {
				if (Object.prototype.hasOwnProperty.call(exactRows, suffix)) {
					total += exactRows[suffix];
				} else {
					total += estimate;
					allExact = false;
				}
			});
			var fmt = (typeof OptiBehaviorLocale === 'object' ? OptiBehaviorLocale.number(total) : String(total));
			setStat('records', allExact ? fmt : (S.storageApprox || '≈') + ' ' + fmt);
		}

		/** Sequential batched exact-count loop (5 suffixes/request). */
		function loadCounts(queue) {
			if (countsDone || !queue.length) {
				countsDone = true;
				$tablesBody.find('.ob-count-spinner').remove();
				updateRecordsTotal();
				return;
			}

			var batch = queue.slice(0, COUNT_BATCH_SIZE);
			var rest = queue.slice(COUNT_BATCH_SIZE);

			ajaxRequest('optibehavior_storage_stats_counts', { tables: batch })
				.done(function(response) {
					if (!response || !response.success || !response.data || !response.data.counts) {
						countsFailed();
						return;
					}
					$.each(response.data.counts, function(suffix, info) {
						exactRows[suffix] = parseInt(info.rows, 10) || 0;
						$tablesBody.find('tr[data-table-suffix="' + suffix + '"] .storage-table-rows')
							.empty()
							.text(info.rows_fmt);
					});
					updateRecordsTotal();
					loadCounts(rest);
				})
				.fail(countsFailed);
		}

		/** Non-blocking count failure: keep "≈" estimates, drop spinners. */
		function countsFailed() {
			countsDone = true;
			$tablesBody.find('.ob-count-spinner').remove();
			updateRecordsTotal();
			showOptiNotice(S.storageCountsFailed || 'Exact row counts could not be loaded — showing estimates (≈).', 'warning');
		}

		/** The "(34)" of the fold header. */
		function setTablesCount(count) {
			var text = (typeof OptiBehaviorLocale === 'object' ? OptiBehaviorLocale.number(count) : String(count));
			$root.find('[data-ob-tables-count]').text('(' + text + ')');
		}

		/** Put the rows in the page and start the exact counts (once). */
		function paintTables() {
			if (pendingTablesHtml === null) { return; }
			$tablesBody.html(pendingTablesHtml);
			pendingTablesHtml = null;
			refreshIcons();
			updateRecordsTotal();
			var suffixes = pendingTablesSuffixes || [];
			pendingTablesSuffixes = null;
			loadCounts(suffixes);
		}

		function loadTables() {
			$tablesBody.html(skeletonRowsHtml(6));
			var requestId = ++tablesRequestId;

			ajaxRequest('optibehavior_storage_stats_tables', null, TABLES_TIMEOUT_MS)
				.done(function(response) {
					if (requestId !== tablesRequestId) { return; }
					if (!response || !response.success || !response.data || !response.data.tables) {
						tablesFailed();
						return;
					}

					var tables = response.data.tables;
					var totals = response.data.totals || {};

					setStat('db_size', totals.db_size_fmt || '');
					setStat('tables', (typeof OptiBehaviorLocale === 'object' ? OptiBehaviorLocale.number(totals.table_count || 0) : String(totals.table_count || 0)));

					estimateRows = {};
					exactRows = {};
					countsDone = false;

					if (!tables.length) {
						setTablesCount(0);
						$tablesBody.html('<tr><td colspan="6" class="ob-storage-empty">' + escapeHtml(S.storageNoTables || 'No database tables found.') + '</td></tr>');
						setStat('records', '0');
						return;
					}

					var maxSize = 0;
					var suffixes = [];
					var html = '';
					$.each(tables, function(_, table) {
						if (table.total_size > maxSize) { maxSize = table.total_size; }
					});
					$.each(tables, function(_, table) {
						estimateRows[table.suffix] = parseInt(table.rows_estimate, 10) || 0;
						suffixes.push(table.suffix);
						html += buildTableRow(table, maxSize);
					});

					// OPT-3712 point 4: the rows (and the exact COUNT(*) of
					// each table) only reach the page when the fold opens.
					// The KPI tiles above are already filled.
					setTablesCount(tables.length);
					pendingTablesHtml = html;
					pendingTablesSuffixes = suffixes;
					updateRecordsTotal();
					if (!$tablesFold.length || $tablesFold.prop('open')) {
						paintTables();
					}
				})
				.fail(function(xhr, textStatus) {
					if (requestId !== tablesRequestId) { return; }
					tablesFailed(textStatus === 'timeout');
				});
		}

		function tablesFailed(isTimeout) {
			$root.find('[data-stat]').removeClass('ob-skeleton').filter('[data-stat!="file_size"]').text('—');
			$tablesBody.html(errorRowHtml(isTimeout === true));
			refreshIcons();
		}

		/**
		 * Batched file scan (OPT-1944): one server step per request, repeated
		 * until state "done"; progress line under the file card; the server
		 * caches the result 12 h ("Recalculate" = restart).
		 */
		var filesBusyTries = 0;
		var filesAskedCause = false;

		function filesProgress(data) {
			var $line = $root.find('.ob-storage-files-progress');
			if (!$line.length) {
				$line = $('<div class="ob-storage-files-progress" role="status" aria-live="polite">'
					+ '<div class="storage-bar-wrapper"><div class="storage-bar storage-bar-low"></div></div>'
					+ '<span class="ob-storage-files-progress-text"></span></div>');
				$root.find('.storage-file-info').append($line);
			}
			$line.find('.storage-bar').css('width', Math.max(2, parseInt(data.progress, 10) || 0) + '%');
			$line.find('.ob-storage-files-progress-text').text(data.progress_text || '');
		}

		function loadFiles(restart) {
			if (restart) {
				$root.find('[data-file-stat]').addClass('ob-skeleton').html('&nbsp;');
			}
			$root.find('.ob-storage-error--files, .ob-storage-files-note').remove();
			filesBusyTries = 0;
			filesAskedCause = false;
			filesStep(restart ? '1' : '0');
		}

		// OPT-3795 point 8: when a move of the data folder ends, "File Storage"
		// is measured again without reloading the page.
		window.optiBehaviorRecalcFileStats = function() {
			loadFiles(true);
		};

		function filesStep(restart) {
			ajaxRequest('optibehavior_storage_stats_files', { restart: restart })
				.done(function(response) {
					if (!response || !response.data) {
						filesFailed('');
						return;
					}
					var data = response.data;
					if (!response.success || data.state === 'error') {
						filesFailed(data.message || '', data.resumable !== false);
						return;
					}
					if (data.state === 'busy') {
						// Another tab is scanning: wait for it (about 2 minutes at most).
						if (++filesBusyTries > 80) { filesFailed(S.storageFilesBusy || ''); return; }
						setTimeout(function() { filesStep('0'); }, 1500);
						return;
					}
					if (data.state === 'running') {
						filesProgress(data);
						filesStep('0');
						return;
					}
					filesDone(data);
				})
				.fail(function(xhr) {
					var status = xhr && xhr.status ? xhr.status : 0;
					var why = (status === 504 || status === 502 || status === 524)
						? (S.storageFilesProxyTimeout || '')
						: (status === 500 ? (S.storageFilesServerError || '') : '');
					// A step killed by PHP left its cause on the server: ask once.
					if (!filesAskedCause) {
						filesAskedCause = true;
						filesStep('0');
						return;
					}
					filesFailed(why, true);
				});
		}

		function filesDone(data) {
					$root.find('.ob-storage-files-progress').remove();
					setStat('file_size', data.total_size_fmt || '');
					setFileStat('path', data.path || '');
					setFileStat('total_size', data.total_size_fmt || '');
					setFileStat('file_count', data.file_count_fmt || '');
					setFileStat('folder_count', data.folder_count_fmt || '');

					$root.find('[data-file-stat="status"]')
						.removeClass('ob-skeleton file-stat-success file-stat-muted')
						.addClass(data.exists ? 'file-stat-success' : 'file-stat-muted')
						.text(data.exists ? (S.storageStatusActive || 'Active') : (S.storageStatusEmpty || 'Empty'));
					$root.find('[data-file-stat-icon="status"]').html('<i data-lucide="' + (data.exists ? 'check-circle' : 'x-circle') + '"></i>');
					$('#ob-storage-file-notice').toggle(!data.exists);

					var note = (data.computed_text || '');
					if (data.unreadable_text) { note += (note ? ' · ' : '') + data.unreadable_text; }
					$root.find('.storage-file-info').append(
						'<div class="ob-storage-files-note">'
						+ '<span>' + escapeHtml(note) + '</span> '
						+ '<button type="button" class="button-link ob-storage-retry" data-retry="files-restart">' + escapeHtml(S.storageRecalculate || 'Recalculate') + '</button>'
						+ '</div>'
					);
					refreshIcons();
		}

		/**
		 * @param {string}  why       Cause sentence from the server (or the HTTP status), '' = generic.
		 * @param {boolean} resumable Retry continues the scan (true) or restarts it.
		 */
		function filesFailed(why, resumable) {
			$root.find('.ob-storage-files-progress').remove();
			setStat('file_size', '—');
			$root.find('[data-file-stat]').removeClass('ob-skeleton').text('—');
			$root.find('.storage-file-info').append(
				'<div class="ob-storage-error ob-storage-error--files">'
				+ '<i data-lucide="alert-circle"></i>'
				+ '<span>' + escapeHtml(S.storageLoadFailed || 'Could not load storage data.')
				+ (why ? ' ' + escapeHtml(why) : '') + '</span>'
				+ '<button type="button" class="button ob-storage-retry" data-retry="' + (resumable === false ? 'files-restart' : 'files') + '">' + escapeHtml(S.storageRetry || 'Retry') + '</button>'
				+ '</div>'
			);
			refreshIcons();
		}

		// Retry re-fires only the failed request.
		$root.on('click', '.ob-storage-retry', function() {
			var retry = $(this).data('retry');
			if (retry === 'files' || retry === 'files-restart') {
				loadFiles(retry === 'files-restart');
			} else {
				$root.find('[data-stat!="file_size"][data-stat]').addClass('ob-skeleton').html('&nbsp;');
				loadTables();
			}
		});

		// OPT-3712 point 4: opening the fold builds the list and asks for the
		// exact row counts; a "?" inside the header never toggles the fold.
		$tablesFold.on('toggle', function() {
			if (this.open) { paintTables(); }
		});
		// Fire both requests in parallel on load.
		loadTables();
		loadFiles();
	});

	// =====================================================================
	// Unified Cleanup Tasks panel (Danger Zone → Scheduled Auto-Cleanup).
	// Run-now queues an immediate one-off cron event of the task's own hook
	// server-side; this JS only posts the whitelisted task id and reflects
	// the queued/duplicate-guard responses. i18n strings come from data
	// attributes rendered on the table (no new localize payload needed).
	// =====================================================================
	jQuery(function($) {
		var $panel = $('#opti-behavior-cleanup-tasks-panel');
		if (!$panel.length || typeof opti_behaviorSettings === 'undefined' || !opti_behaviorSettings.smartCleanupNonce) {
			return;
		}

		var $table = $('#opti-behavior-cleanup-tasks-table');

		function i18n(key, fallback) {
			var value = $table.data(key);
			return (typeof value === 'string' && value !== '') ? value : fallback;
		}

		function applyOverviewRow(task) {
			var $row = $panel.find('[data-cleanup-task-row="' + task.id + '"]');
			if (!$row.length) {
				return;
			}
			var nextText;
			if (task.queued) {
				nextText = i18n('i18nQueued', 'Queued — runs shortly');
			} else if (task.next_run_display) {
				nextText = task.next_run_display;
			} else if (task.kind === 'one-off') {
				nextText = task.status || '—';
			} else {
				nextText = i18n('i18nNotScheduled', 'Not scheduled');
			}
			$row.find('.ob-ct-next .ct-next-value').text(nextText);
			// Honest schedule-state note (empty string = nothing to explain).
			var $note = $row.find('.ob-ct-next .ct-next-note');
			if (task.next_run_note) {
				$note.text(task.next_run_note).show();
			} else {
				$note.text('').hide();
			}
			$row.find('.ob-ct-last').text(task.last_run_display || '—');
			if (task.frequency) {
				$row.find('.ob-ct-frequency').text(task.frequency);
			}
		}

		var $history = $('#opti-behavior-cleanup-history');

		function refreshOverview(done) {
			$.post(opti_behaviorSettings.ajaxUrl || ajaxurl, {
				action: 'optibehavior_cleanup_tasks_overview',
				nonce: opti_behaviorSettings.smartCleanupNonce
			}).done(function(response) {
				var data = (response && response.success && response.data) ? response.data : null;
				if (data && data.tasks) {
					data.tasks.forEach(applyOverviewRow);
				}
				if (data && typeof data.history_html === 'string' && $history.length) {
					$history.html(data.history_html);
					if (window.lucide && typeof window.lucide.createIcons === 'function') {
						window.lucide.createIcons();
					}
				}
				if (done) {
					done(data);
				}
			}).fail(function() {
				if (done) {
					done(null);
				}
			});
		}

		// After "Run now", keep re-syncing the rows and the Cleanup History
		// until the background job has replaced its "Queued" marker with the
		// run's results (continuation ticks included), capped at ~2 minutes.
		var RUN_WATCH_MAX_POLLS = 40;
		var RUN_WATCH_INTERVAL = 3000;

		function watchRun(taskId, attempt) {
			setTimeout(function() {
				refreshOverview(function(data) {
					var stillQueued = !data;
					if (data && data.tasks) {
						data.tasks.forEach(function(task) {
							if (task.id === taskId && task.queued) {
								stillQueued = true;
							}
						});
					}
					if ($history.find('[data-history-type="' + taskId + '"][data-history-status="queued"]').length) {
						stillQueued = true;
					}
					if (stillQueued && attempt < RUN_WATCH_MAX_POLLS) {
						watchRun(taskId, attempt + 1);
					}
				});
			}, attempt === 0 ? 2500 : RUN_WATCH_INTERVAL);
		}

		// Configure / settings anchors may target cards on another Danger Zone
		// sub-tab (e.g. Data Retention lives on Smart Cleanup while this panel
		// lives on Scheduled Auto-Cleanup), and may point at or into a
		// collapsed <details> block (the Conditional Cleanup expert rules).
		// Activate the owning sub-tab, expand any collapsed <details>, then
		// scroll the target into view so it is visible on arrival.
		$panel.on('click', '.cleanup-task-configure, .cleanup-task-link', function(e) {
			var href = $(this).attr('href') || '';
			if (href.charAt(0) !== '#' || href.length < 2) {
				return;
			}
			var $target = $(href);
			if (!$target.length) {
				return;
			}
			e.preventDefault();

			var $ownerTab = $target.closest('.danger-tab-panel');
			if ($ownerTab.length && !$ownerTab.hasClass('active')) {
				$('.danger-zone-tab[data-danger-tab="' + $ownerTab.data('danger-tab') + '"]').trigger('click');
			}

			// Expand the target itself and every ancestor <details> before
			// scrolling — a closed <details> hides its content entirely.
			$target.filter('details').prop('open', true);
			$target.parents('details').prop('open', true);

			$target[0].scrollIntoView({ behavior: 'smooth', block: 'start' });
		});

		$panel.on('click', '.ob-cleanup-task-run', function() {
			var $btn = $(this);
			var $row = $btn.closest('tr');
			var $msg = $row.find('.ob-cleanup-task-msg');

			$btn.prop('disabled', true);
			$msg.text(i18n('i18nQueueing', 'Queueing…'));

			$.post(opti_behaviorSettings.ajaxUrl || ajaxurl, {
				action: 'optibehavior_cleanup_task_run',
				nonce: opti_behaviorSettings.smartCleanupNonce,
				task: $btn.data('task')
			}).done(function(response) {
				var data = (response && response.data) || {};
				$msg.text(data.message || '');
				if (response && response.success) {
					$row.find('.ob-ct-next .ct-next-value').text(i18n('i18nQueued', 'Queued — runs shortly'));
				}
				// Re-sync rows + Cleanup History until the background run lands.
				watchRun(String($btn.data('task')), 0);
			}).fail(function() {
				$msg.text(i18n('i18nError', 'Request failed. Please try again.'));
			}).always(function() {
				setTimeout(function() {
					$btn.prop('disabled', false);
				}, 2500);
			});
		});

		// "Run all now": one request queues every runnable task, staggered
		// server-side; per-row messages come back in data.results.
		var $runAllModal = $('#opti-behavior-run-all-modal');

		$panel.on('click', '#ob-cleanup-tasks-run-all', function() {
			$runAllModal.fadeIn(200);
			if (typeof lucide !== 'undefined') { lucide.createIcons(); }
			$('#opti-behavior-confirm-run-all-btn').trigger('focus');
		});

		$runAllModal.on('click', '.opti-behavior-modal-close, .opti-behavior-modal-cancel, .opti-behavior-modal-overlay', function(e) {
			if ($(e.target).is('.opti-behavior-modal-overlay, .opti-behavior-modal-close, .opti-behavior-modal-cancel')) {
				$runAllModal.fadeOut(200);
			}
		});

		$(document).on('keydown', function(e) {
			if (e.key === 'Escape' && $runAllModal.is(':visible')) {
				$runAllModal.fadeOut(200);
			}
		});

		$runAllModal.on('click', '#opti-behavior-confirm-run-all-btn', function() {
			var $btn = $('#ob-cleanup-tasks-run-all');
			var $msg = $('#ob-cleanup-tasks-run-all-msg');

			$runAllModal.fadeOut(200);
			$btn.prop('disabled', true);
			$msg.text(i18n('i18nQueueing', 'Queueing…'));

			$.post(opti_behaviorSettings.ajaxUrl || ajaxurl, {
				action: 'optibehavior_cleanup_tasks_run_all',
				nonce: opti_behaviorSettings.smartCleanupNonce
			}).done(function(response) {
				var data = (response && response.data) || {};
				var lastQueued = '';
				$msg.text(data.message || '');
				$.each(data.results || {}, function(taskId, result) {
					var $row = $panel.find('[data-cleanup-task-row="' + taskId + '"]');
					$row.find('.ob-cleanup-task-msg').text(result.message || '');
					if (result.success) {
						$row.find('.ob-ct-next .ct-next-value').text(i18n('i18nQueued', 'Queued — runs shortly'));
						lastQueued = String(taskId);
					}
				});
				// Overview refresh re-syncs every row; follow the last task queued.
				if (lastQueued) {
					watchRun(lastQueued, 0);
				}
			}).fail(function() {
				$msg.text(i18n('i18nError', 'Request failed. Please try again.'));
			}).always(function() {
				setTimeout(function() {
					$btn.prop('disabled', false);
				}, 2500);
			});
		});
	});

	// Storage settings (OPT-3196 / OPT-3199): the fields of a mode are only
	// shown when that mode is chosen. Without JS every block stays visible, so
	// the forms keep working.
	jQuery(function($) {
		// OPT-3712 point 1: the "?" of a choice card lives inside its <label>.
		// assets/js/tooltips.js already pins the bubble and stops the click
		// there, so the radio does not move; nothing to add here.
		if (!$('[data-ob-store-mode], [data-ob-store-panel]').length) {
			return;
		}

		function syncGroup(group) {
			var $groupModes = $('[data-ob-store-mode="' + group + '"]');
			var chosen = $groupModes.filter(':checked').val() || '';

			$groupModes.each(function() {
				$(this).closest('.ob-store-choice').toggleClass('is-selected', this.checked);
			});

			$('[data-ob-store-reveal="' + group + '"]').each(function() {
				if ($(this).attr('data-ob-store-mode-value') === chosen) {
					$(this).removeAttr('hidden');
				} else {
					$(this).attr('hidden', 'hidden');
				}
			});

			// OPT-3795 point 10: the words of the one primary button of the
			// folder block say what the click will do.
			if (group === 'folder') {
				$('[data-ob-store-label-default]').each(function() {
					var $btn = $(this);
					var label = chosen === 'custom'
						? $btn.attr('data-ob-store-label-custom')
						: $btn.attr('data-ob-store-label-default');
					if (label) {
						$btn.text(label);
					}
				});
			}
		}

		// Delegated: a block re-rendered by AJAX keeps every behaviour.
		$(document).on('change', '[data-ob-store-mode]', function() {
			syncGroup($(this).attr('data-ob-store-mode'));
		});

		// The compact "Files already recorded" radios only move the selected ring.
		$(document).on('change', '.ob-store-choices--compact input[type="radio"]', function() {
			var name = $(this).attr('name');
			$('input[name="' + name + '"]').each(function() {
				$(this).closest('.ob-store-choice').toggleClass('is-selected', this.checked);
			});
		});

		function syncAllGroups() {
			$.each(['folder', 'db'], function(i, group) {
				syncGroup(group);
			});
		}

		syncAllGroups();

		/*
		 * OPT-3795 (HX 15/11, points 6 to 10): the two storage blocks act
		 * without ever reloading the page. Every button posts to one endpoint,
		 * the block comes back rendered — message included, under its own
		 * buttons — and while a move runs a poll both refreshes the figures and
		 * pushes the job one round further, so it advances as long as the page
		 * stays open, with or without WP-Cron.
		 */
		var cfg = (typeof opti_behaviorSettings !== 'undefined') ? opti_behaviorSettings : null;
		if (!cfg || !cfg.storagePanelNonce) {
			return;
		}

		var PANEL_STRINGS = cfg.strings || {};
		var POLL_MS = 2500;
		/*
		 * One clock of its own, 2.5 s, for both blocks (Bras droit 15/11,
		 * defect 1): the first version only armed a timeout when the block
		 * already said "running", so a block that opened on an old "Finished",
		 * or a job that had not flipped to "running" yet, stayed frozen until
		 * something else (the WordPress heartbeat, every 30-70 s) refreshed the
		 * screen. The clock ticks on its own, never on wp.heartbeat, and a
		 * click arms a few ticks so the change is seen within 2.5 s.
		 */
		var pollClock = null;
		var armedTicks = { folder: 0, db: 0 };
		var inFlight = { folder: false, db: false };
		/*
		 * The round of real work (copying files, copying rows) runs in a
		 * request of its own, next to the poll. Measured in a browser on
		 * 15/11: when one request did both, its answer took 2.5 to 5 s, the
		 * next tick found the block still in flight and skipped it, and the
		 * figures only moved every 5 to 7.5 s. The repaint now stays short and
		 * keeps the 2.5 s HX asked for, while the move keeps advancing.
		 */
		var workInFlight = { folder: false, db: false };
		var ARM_TICKS = 4;
		var lastClicked = null;
		/*
		 * One id per page load, sent with every request: the server re-prints
		 * the answer of a click in the polls of THIS page only, so a page
		 * opened later is never greeted by an old sentence (point 7).
		 */
		var PAGE_ID = 'p' + String(Date.now()) + String(Math.floor(Math.random() * 100000));

		function panelOf(block) {
			return $('[data-ob-store-panel="' + block + '"]').first();
		}

		function statusOf(block) {
			return panelOf(block).attr('data-ob-store-status') || '';
		}

		function opFromButton($btn) {
			var explicit = $btn.attr('data-ob-store-op');
			if (explicit) {
				return { op: explicit, direction: $btn.attr('data-ob-store-direction') || '' };
			}

			var name = $btn.attr('name') || '';
			var value = $btn.attr('value') || '';

			if (name === 'opti_behavior_storage_location_submit' || name === 'opti_behavior_db_location_submit') {
				return { op: 'save', direction: '' };
			}
			if (name === 'opti_behavior_db_location_test') {
				return { op: 'test', direction: '' };
			}
			if (name === 'opti_behavior_storage_migration_action' || name === 'opti_behavior_db_migration_action') {
				return { op: value, direction: '' };
			}

			return null;
		}

		/*
		 * OPT-3870: a block is repainted every 2.5 s, and a click that lands
		 * while the node is being replaced is lost (seen in the browser: the
		 * button went away under the pointer between mousedown and mouseup).
		 * While a mouse button is held down on a block, the repaint waits.
		 */
		var pressedOn = null;
		$(document).on('mousedown', '[data-ob-store-panel]', function() {
			pressedOn = $(this).attr('data-ob-store-panel') || null;
		});
		/*
		 * OPT-3908 (defect HX saw on stag, 17/11): a poll must not undo a
		 * choice that is not saved yet. As soon as the owner touches a control
		 * of a block — the "Custom folder" radio, the path, the database name —
		 * that block is "dirty" and keeps its form as it is until the owner's
		 * next click (save, start, pause) answers with a fresh panel.
		 */
		var dirty = { folder: false, db: false };
		$(document).on('input change', '[data-ob-store-panel] input, [data-ob-store-panel] select, [data-ob-store-panel] textarea', function() {
			var dirtyBlock = $(this).closest('[data-ob-store-panel]').attr('data-ob-store-panel');
			if (dirtyBlock && Object.prototype.hasOwnProperty.call(dirty, dirtyBlock)) {
				dirty[dirtyBlock] = true;
			}
		});

		$(document).on('mouseup dragend', function() {
			pressedOn = null;
		});

		/*
		 * A poll must never wipe what the owner is TYPING in that block — and
		 * nothing else (OPT-3870, the defect HX saw on stag): the first version
		 * refused to repaint whenever any INPUT / SELECT inside the block had
		 * the focus, and a click on Pause or on a speed radio leaves the focus
		 * on that radio. From then on every poll only updated the status
		 * attribute, so the bar stayed on "0% done" until the page was
		 * reloaded. Radios, checkboxes and buttons hold nothing to lose.
		 */
		var TYPED_IN = /^(text|search|url|tel|email|password|number|)$/;
		function isTypingIn($panel) {
			var el = document.activeElement;
			if (!el || !$panel.length) {
				return false;
			}

			var tag = el.tagName || '';
			if ('TEXTAREA' !== tag && 'INPUT' !== tag) {
				return false;
			}
			if ('INPUT' === tag && !TYPED_IN.test((el.getAttribute('type') || '').toLowerCase())) {
				return false;
			}

			return $.contains($panel.get(0), el);
		}

		function refreshIcons($panel) {
			if (window.lucide && typeof window.lucide.createIcons === 'function') {
				try {
					window.lucide.createIcons();
				} catch (e) {}
			}
			if (typeof window.reinitSmartTooltips === 'function') {
				try {
					window.reinitSmartTooltips();
				} catch (e) {}
			}
			if ($panel && $panel.length) {
				$panel.attr('tabindex', '-1');
			}
		}

		/*
		 * OPT-3870: a block whose repaint is held back (typing, mouse down)
		 * still has to show the figures of a running job. After HOLD_MAX_MS the
		 * poll repaints it and puts the typed fields — and the focus — back.
		 */
		var lastPaint = { folder: 0, db: 0 };
		var HOLD_MAX_MS = 12000;

		/*
		 * OPT-3908: a poll repaints the LIVE parts of a block only — the state
		 * pill, the bar, the figures, the buttons of the move — never the form
		 * where the owner chooses the folder or types the database name. The
		 * server prints those parts inside `[data-ob-store-live]` wrappers, so
		 * each one is swapped in place and everything else is left alone.
		 *
		 * Returns true when at least one live part was found and swapped.
		 */
		function paintLive(block, html, previousStatus) {
			var $panel = panelOf(block);
			if (!$panel.length || !html) {
				return false;
			}

			var $fetched = $('<div></div>').html(html);
			var $source = $fetched.find('[data-ob-store-panel="' + block + '"]').first();
			if (!$source.length) {
				$source = $fetched;
			}

			var $zones = $panel.find('[data-ob-store-live]');
			if (!$zones.length) {
				return false;
			}

			var swapped = false;
			$zones.each(function() {
				var $zone = $(this);
				var key = $zone.attr('data-ob-store-live');
				var $fresh = $source.find('[data-ob-store-live="' + key + '"]').first();
				if (!key || !$fresh.length) {
					return;
				}

				// The move bar has controls of its own (the speed radios, in a
				// fold): what the owner opened or picked there is put back.
				var folds = [];
				$zone.find('details').each(function() {
					folds.push(!!this.open);
				});
				var picked = [];
				$zone.find('input[type="radio"], input[type="checkbox"]').each(function() {
					if (this.name) {
						picked.push({ name: this.name, value: this.value, checked: !!this.checked });
					}
				});

				$zone.html($fresh.html());
				swapped = true;

				$zone.find('details').each(function(i) {
					if (i < folds.length) {
						this.open = folds[i];
					}
				});
				if (dirty[block]) {
					$.each(picked, function(i, control) {
						$zone.find('[name="' + control.name + '"]').filter(function() {
							return this.value === control.value;
						}).prop('checked', control.checked);
					});
				}
			});

			if (!swapped) {
				return false;
			}

			$panel.attr('data-ob-store-status', $source.attr('data-ob-store-status') || '');
			lastPaint[block] = Date.now();
			refreshIcons($panel);
			syncAllGroups();

			// Point 8 of OPT-3795: the move just ended = "File Storage" is
			// measured again, still without a reload.
			if ('folder' === block && 'done' === statusOf(block) && 'running' === previousStatus
				&& typeof window.optiBehaviorRecalcFileStats === 'function') {
				window.optiBehaviorRecalcFileStats();
			}

			return true;
		}

		function paintPanelKeepingTyping(block, html, previousStatus) {
			var $panel = panelOf(block);
			var typed = [];
			var focused = '';
			var caret = null;

			$panel.find('input, select, textarea').each(function() {
				var name = this.name || '';
				if (!name || 'radio' === this.type || 'checkbox' === this.type) {
					return;
				}
				typed.push({ name: name, value: $(this).val() });
				if (this === document.activeElement) {
					focused = name;
					caret = (typeof this.selectionStart === 'number') ? this.selectionStart : null;
				}
			});

			paintPanel(block, html, previousStatus);

			var $fresh = panelOf(block);
			$.each(typed, function(i, field) {
				$fresh.find('[name="' + field.name + '"]').val(field.value);
			});

			if (focused) {
				var $back = $fresh.find('[name="' + focused + '"]').first();
				if ($back.length) {
					$back.trigger('focus');
					if (null !== caret && $back.get(0).setSelectionRange) {
						try {
							$back.get(0).setSelectionRange(caret, caret);
						} catch (e) {}
					}
				}
			}
		}

		function paintPanel(block, html, previousStatus) {
			var $panel = panelOf(block);
			if (!$panel.length || !html) {
				return;
			}

			// Point 6: the owner must not lose their place. Replacing a block
			// changes its height, and the browser scrolls when the node that
			// had the focus disappears: the position is put back by hand.
			var scrollY = window.scrollY || window.pageYOffset || 0;

			$panel.replaceWith(html);
			lastPaint[block] = Date.now();
			// A whole block printed again = the server's answer to a click of
			// the owner: nothing of theirs is waiting any more (OPT-3908).
			dirty[block] = false;
			var $fresh = panelOf(block);
			refreshIcons($fresh);
			syncAllGroups();

			if (Math.abs((window.scrollY || window.pageYOffset || 0) - scrollY) > 2) {
				window.scrollTo(0, scrollY);
			}

			// Point 8: the move just ended = "File Storage" is measured again,
			// still without a reload.
			var status = $fresh.attr('data-ob-store-status') || '';
			if (block === 'folder' && status === 'done' && previousStatus === 'running'
				&& typeof window.optiBehaviorRecalcFileStats === 'function') {
				window.optiBehaviorRecalcFileStats();
			}

			scheduledPoll(block);
		}

		function showPanelError(block, message) {
			var $panel = panelOf(block);
			if (!$panel.length) {
				return;
			}
			$panel.find('.ob-store-panel-error').remove();
			$('<div class="ob-store-result is-error ob-store-panel-error" role="alert"><p></p></div>')
				.find('p').text(message).end()
				.appendTo($panel);
		}

		function request(block, op, direction, $form, $btn) {
			var data = {
				action: 'opti_behavior_storage_panel',
				nonce: cfg.storagePanelNonce,
				ob_block: block,
				ob_op: op,
				ob_page: PAGE_ID,
				ob_direction: direction || ''
			};

			if ($form && $form.length) {
				$.each($form.serializeArray(), function(i, field) {
					data[field.name] = field.value;
				});
			}
			if ($btn && $btn.length && $btn.attr('name')) {
				data[$btn.attr('name')] = $btn.attr('value') || '1';
			}

			var previousStatus = statusOf(block);
			var $panel = panelOf(block);
			var restore = null;

			if ($btn && $btn.length) {
				restore = $btn.text();
				$btn.prop('disabled', true).text(PANEL_STRINGS.storagePanelBusy || 'Working…');
			}
			$panel.addClass('is-ob-store-busy');

			return $.post(cfg.ajaxUrl, data)
				.done(function(response) {
					if (!response || !response.success || !response.data) {
						showPanelError(block, (response && response.data && response.data.message)
							|| PANEL_STRINGS.storagePanelFailed
							|| 'The request did not go through.');
						if ($btn && $btn.length && restore !== null) {
							$btn.prop('disabled', false).text(restore);
						}
						$panel.removeClass('is-ob-store-busy');
						return;
					}
					paintPanel(block, response.data.html, previousStatus);
				})
				.fail(function() {
					showPanelError(block, PANEL_STRINGS.storagePanelFailed || 'The request did not go through.');
					if ($btn && $btn.length && restore !== null) {
						$btn.prop('disabled', false).text(restore);
					}
					$panel.removeClass('is-ob-store-busy');
				});
		}

		function poll(block) {
			var $panel = panelOf(block);
			if (!$panel.length || inFlight[block]) {
				return;
			}

			var previousStatus = statusOf(block);
			inFlight[block] = true;

			$.post(cfg.ajaxUrl, {
				action: 'opti_behavior_storage_panel',
				nonce: cfg.storagePanelNonce,
				ob_block: block,
				ob_op: 'poll',
				ob_page: PAGE_ID
			}).done(function(response) {
				inFlight[block] = false;
				if (!response || !response.success || !response.data) {
					return;
				}
				var status = response.data.status || '';

				// OPT-3908: a poll never replaces the whole block any more. It
				// repaints the live parts (bar, figures, state) and leaves the
				// form — radios, folder path, database name — untouched. The
				// owner's unsaved work can no longer be wiped 1.5 s later.
				var held = isTypingIn(panelOf(block)) || pressedOn === block || dirty[block];
				if (held && (Date.now() - (lastPaint[block] || 0)) < HOLD_MAX_MS) {
					panelOf(block).attr('data-ob-store-status', status);
					armAfterPoll(block, status);
					return;
				}

				if (paintLive(block, response.data.html, previousStatus)) {
					armAfterPoll(block, status);
					return;
				}

				// No live wrapper in this block (an older markup): the old
				// behaviour, which at least keeps what is being typed.
				if (held) {
					paintPanelKeepingTyping(block, response.data.html, previousStatus);
				} else {
					paintPanel(block, response.data.html, previousStatus);
				}
				armAfterPoll(block, status);
			}).fail(function() {
				inFlight[block] = false;
			});
		}

		// A click (or a repaint) arms the clock: the next ticks run even before
		// the block says "running", so a start is followed within 2.5 s.
		function scheduledPoll(block) {
			armedTicks[block] = ARM_TICKS;
			startPollClock();
		}

		/*
		 * OPT-3908: the clock only follows a job that really moves. A poll that
		 * answers anything else than "running" (idle, paused, done, cancelled,
		 * error) disarms the block, so a screen at rest stops asking the server
		 * — and stops repainting anything at all. The next click re-arms it.
		 */
		function armAfterPoll(block, status) {
			if ('running' !== status) {
				armedTicks[block] = 0;
			}
		}

		function shouldPoll(block) {
			if (!panelOf(block).length) {
				return false;
			}
			if (statusOf(block) === 'running') {
				return true;
			}

			return armedTicks[block] > 0;
		}

		// One round of the job, in its own request: the answer is thrown away,
		// the next poll shows what it did.
		function work(block) {
			if (workInFlight[block] || statusOf(block) !== 'running') {
				return;
			}

			workInFlight[block] = true;
			$.post(cfg.ajaxUrl, {
				action: 'opti_behavior_storage_panel',
				nonce: cfg.storagePanelNonce,
				ob_block: block,
				ob_op: 'work',
				ob_page: PAGE_ID
			}).always(function() {
				workInFlight[block] = false;
			});
		}

		function pollTick() {
			var asked = 0;
			$.each(['folder', 'db'], function(i, block) {
				var want = shouldPoll(block);
				if (armedTicks[block] > 0) {
					armedTicks[block]--;
				}
				if (want) {
					asked++;
					poll(block);
					work(block);
				}
			});

			// OPT-3908: nothing to follow any more = no clock at all, instead of
			// two admin-ajax calls every 2.5 s on a screen that is at rest.
			if (!asked && pollClock) {
				clearInterval(pollClock);
				pollClock = null;
			}
		}

		function startPollClock() {
			if (pollClock) {
				return;
			}
			pollClock = setInterval(pollTick, POLL_MS);
		}

		$(document).on('mousedown keydown', '[data-ob-store-panel] button[type="submit"]', function() {
			lastClicked = this;
		});

		$(document).on('submit', '[data-ob-store-panel] form', function(e) {
			var $form = $(this);
			var $panel = $form.closest('[data-ob-store-panel]');
			var block = $panel.attr('data-ob-store-panel');
			var submitter = (e.originalEvent && e.originalEvent.submitter) || lastClicked;
			lastClicked = null;

			if (!block || !submitter || !$.contains(this, submitter)) {
				return;
			}

			var $btn = $(submitter);
			var asked = opFromButton($btn);
			if (!asked || !asked.op) {
				// Unknown button: leave the plain form post alone.
				return;
			}

			e.preventDefault();
			request(block, asked.op, asked.direction, $form, $btn);
		});

		// A move already running when the page opens keeps moving (point 8).
		$.each(['folder', 'db'], function(i, block) {
			if (panelOf(block).length) {
				scheduledPoll(block);
			}
		});

		/*
		 * OPT-3721 — "Give deleted space back to the disk" card. The three
		 * endpoints (status / start / cancel) only read and queue: the rebuild
		 * itself runs in the background, so this controller starts it, stops
		 * what has not started yet, and follows the pass without reloading.
		 */
		var RECLAIM_MS = 5000;
		var reclaimClock = null;
		var reclaimBusy = false;

		function reclaimCard() {
			return $('[data-ob-reclaim]').first();
		}

		function reclaimSay(message, isError) {
			var $card = reclaimCard();
			var $box = $card.find('[data-ob-reclaim-msg]');
			if (!$box.length) {
				return;
			}
			$box.toggleClass('is-error', !!isError).toggleClass('is-ok', !isError);
			$box.find('[data-ob-reclaim-msg-text]').text(message || '');
			$box.prop('hidden', !message);
		}

		function reclaimNumber(value) {
			if (window.OptiBehaviorLocale && typeof window.OptiBehaviorLocale.number === 'function') {
				return window.OptiBehaviorLocale.number(value);
			}
			return String(value);
		}

		/*
		 * OPT-3724 — progress of the pass, table by table, in the block
		 * [data-ob-reclaim-run] (same shape as the folder / table move block).
		 * The sentences are printed by PHP in data-tpl-* so nothing new has to
		 * be translated on the JS side.
		 */
		function reclaimProgress(data) {
			var $run = reclaimCard().find('[data-ob-reclaim-run]');
			if (!$run.length) {
				return;
			}

			var running = data.running || '';
			// The start answer names the tables it queued, the status answer the
			// ones still waiting: both feed the same progress block.
			var queue = data.queue || data.queued || [];
			var left = queue.length;
			var remaining = left + (running ? 1 : 0);

			var $total = $run.find('[data-ob-reclaim-total-tables]');
			var total = parseInt($total.attr('data-ob-count') || '0', 10) || 0;
			if (remaining > total) {
				total = remaining;
			}
			$total.attr('data-ob-count', total).text(reclaimNumber(total));
			$run.find('[data-ob-reclaim-left]').text(reclaimNumber(left));

			var done = total > 0 ? total - remaining : 0;
			var pct = total > 0 ? Math.round((done / total) * 100) : 0;
			$run.find('[data-ob-reclaim-bar]').css('width', pct + '%');

			var $step = $run.find('[data-ob-reclaim-step]');
			if (running) {
				$step.text(($step.attr('data-tpl-table') || '%s').replace('%s', running));
			} else {
				$step.text($step.attr('data-tpl-wait') || '');
			}

			$run.find('[data-ob-reclaim-pill]')
				.toggleClass('is-running', !!running)
				.toggleClass('is-queued', !running);
			$run.prop('hidden', remaining === 0);
		}

		function reclaimPaint(data) {
			var $card = reclaimCard();
			if (!$card.length || !data) {
				return;
			}

			var running = data.running || '';
			// The start answer names the tables it queued, the status answer the
			// ones still waiting: both feed the same progress block.
			var queue = data.queue || data.queued || [];
			var busy = !!running || queue.length > 0;
			$card.attr('data-ob-reclaim-status', busy ? 'running' : '');
			$card.find('[data-ob-reclaim-start]').prop('disabled', busy);
			$card.find('[data-ob-reclaim-why]').prop('hidden', busy);
			reclaimProgress(data);

			if (running) {
				var tpl = PANEL_STRINGS.reclaimRunning || 'Rebuilding %s…';
				reclaimSay(tpl.replace('%s', running), false);
			} else if (queue.length) {
				reclaimSay(PANEL_STRINGS.reclaimQueued || '', false);
			}

			if (!busy && reclaimClock) {
				// The pass is over: the figures of the card are rendered by
				// PHP, so one plain reload of this screen shows the new sizes.
				clearInterval(reclaimClock);
				reclaimClock = null;
			}
		}

		function reclaimFollow() {
			if (reclaimClock) {
				return;
			}
			reclaimClock = setInterval(function() {
				if (reclaimBusy || !reclaimCard().length) {
					return;
				}
				reclaimBusy = true;
				$.post(cfg.ajaxUrl, {
					action: 'opti_behavior_reclaim_space_status',
					nonce: cfg.reclaimNonce
				}).done(function(response) {
					reclaimBusy = false;
					if (response && response.success) {
						reclaimPaint(response.data);
					}
				}).fail(function() {
					reclaimBusy = false;
				});
			}, RECLAIM_MS);
		}

		function reclaimAsk(action, $btn) {
			var $card = reclaimCard();
			if (!$card.length || !cfg.reclaimNonce) {
				return;
			}

			var restore = $btn && $btn.length ? $btn.text() : null;
			if ($btn && $btn.length) {
				$btn.prop('disabled', true).text(PANEL_STRINGS.reclaimWorking || 'Starting…');
			}

			$.post(cfg.ajaxUrl, {
				action: action,
				nonce: cfg.reclaimNonce,
				tables: '',
				disk_ack: $card.find('[data-ob-reclaim-ack]').prop('checked') ? '1' : ''
			}).done(function(response) {
				if ($btn && $btn.length && restore !== null) {
					$btn.text(restore).prop('disabled', false);
				}
				if (!response || !response.success) {
					reclaimSay((response && response.data && response.data.message)
						|| PANEL_STRINGS.reclaimFailed
						|| 'The request did not go through.', true);
					return;
				}

				var data = response.data || {};
				if (action === 'opti_behavior_reclaim_space_cancel') {
					reclaimSay(PANEL_STRINGS.reclaimStopped || '', false);
				} else if (data.message) {
					reclaimSay(data.message, false);
				} else if (!data.queued || !data.queued.length) {
					reclaimSay(PANEL_STRINGS.reclaimNothing || '', false);
				} else {
					reclaimSay(PANEL_STRINGS.reclaimQueued || '', false);
				}

				reclaimPaint(data);
				reclaimFollow();
			}).fail(function() {
				if ($btn && $btn.length && restore !== null) {
					$btn.text(restore).prop('disabled', false);
				}
				reclaimSay(PANEL_STRINGS.reclaimFailed || 'The request did not go through.', true);
			});
		}

		$(document).on('click', '[data-ob-reclaim-start]', function(e) {
			e.preventDefault();
			reclaimAsk('opti_behavior_reclaim_space_start', $(this));
		});

		$(document).on('click', '[data-ob-reclaim-cancel]', function(e) {
			e.preventDefault();
			reclaimAsk('opti_behavior_reclaim_space_cancel', $(this));
		});

		// A rebuild still going when the page opens is followed at once.
		if (reclaimCard().attr('data-ob-reclaim-status') === 'running') {
			reclaimFollow();
		}
	});

})();
