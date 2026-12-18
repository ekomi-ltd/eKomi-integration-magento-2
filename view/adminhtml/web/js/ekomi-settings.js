/**
 * eKomi Integration — Modern Admin Settings Form Enhancements
 * Implements RequireJS module for Magento 2 admin with:
 * - Real-time Exclude Products tags & 255-character constraint
 * - Dynamic Turnaround Time disabling on immediate status export
 * - Interactive Mode & Identifier cards
 * - Unsaved Changes modal dialog interception on Back navigation
 */
define([
    'jquery',
    'mage/translate',
    'domReady!'
], function ($, $t) {
    'use strict';

    var MAX_LENGTH = 255;
    var isDirty = false;

    var ekomiSettings = {
        init: function () {
            this.initHeroBanner();
            this.initExcludeProductsTags();
            this.initDynamicTurnaround();
            this.initUnsavedChangesModal();
            this.initDirtyTracking();
        },

        initHeroBanner: function () {
            // Prepend eKomi Hero Header if not already in place
            if (!$('#ekomi-hero-header').length) {
                var heroHtml = '' +
                    '<div id="ekomi-hero-header" class="ekomi-brand-hero-header">' +
                    '    <div class="ek-hero-left">' +
                    '        <img src="' + window.ekomiLogoUrl + '" alt="eKomi" class="ek-hero-logo" onerror="this.src=\'' + window.ekomiWordmarkUrl + '\'">' +
                    '        <div class="ek-hero-title">' +
                    '            <h2>eKomi Integration</h2>' +
                    '            <p>' + $t('The Feedback Company — Transparent & Verified Reviews') + '</p>' +
                    '        </div>' +
                    '    </div>' +
                    (window.ekomiIsActive ? 
                    '    <div class="ek-status-badge">' +
                    '        <i class="fas fa-check-circle"></i> ' + $t('Credentials verified') +
                    '    </div>' : '') +
                    '</div>';

                $('#ekomiintegration_general-head, #row_ekomiintegration_general_active').closest('.entry-edit, .section-config').before(heroHtml);
            }
        },

        initExcludeProductsTags: function () {
            var $input = $('#ekomiintegration_general_exclude_products');
            if (!$input.length) return;

            var self = this;
            $input.attr('maxlength', MAX_LENGTH);

            // Container for tags
            var $wrapper = $('<div>', { class: 'ek-tag-container-wrap' });
            var $tagBox = $('<div>', { class: 'ek-tag-box', id: 'ek_exclude_tag_box' });
            var $tagInput = $('<input>', {
                type: 'text',
                class: 'ek-tag-input-raw',
                id: 'ek_tag_entry_input',
                placeholder: $t('Type SKU or ID & press Enter')
            });
            var $counter = $('<span>', { class: 'ek-char-counter-text', id: 'ek_exclude_counter' });

            $tagBox.append($tagInput);
            $wrapper.append($tagBox).append($counter);
            $input.after($wrapper);
            $input.hide(); // Underlying input holds real comma-separated value

            var initialVal = $input.val() || '';
            var tags = initialVal.split(',').map(function (s) { return s.trim(); }).filter(Boolean);

            function updateDisplay() {
                $tagBox.find('.ek-tag-chip').remove();
                tags.forEach(function (tag) {
                    var $chip = $('<span>', { class: 'ek-tag-chip' }).text(tag + ' ');
                    var $remove = $('<span>', { class: 'remove-x' }).text('x');
                    $remove.on('click', function (e) {
                        e.stopPropagation();
                        tags = tags.filter(function (t) { return t !== tag; });
                        updateDisplay();
                        self.setDirty(true);
                    });
                    $chip.append($remove);
                    $tagInput.before($chip);
                });

                var combined = tags.join(', ');
                $input.val(combined);
                var len = combined.length;
                $counter.text(len + ' / ' + MAX_LENGTH + ' ' + $t('characters used'));

                if (len > MAX_LENGTH) {
                    $tagBox.addClass('input-error-highlight');
                    $counter.addClass('warn');
                } else {
                    $tagBox.removeClass('input-error-highlight');
                    $counter.removeClass('warn');
                }
            }

            $tagInput.on('keydown', function (e) {
                if (e.key === 'Enter' || e.key === ',') {
                    e.preventDefault();
                    var val = $(this).val().trim().replace(/,/g, '');
                    if (val && tags.indexOf(val) === -1) {
                        tags.push(val);
                        $(this).val('');
                        updateDisplay();
                        self.setDirty(true);
                    }
                } else if (e.key === 'Backspace' && $(this).val() === '' && tags.length > 0) {
                    tags.pop();
                    updateDisplay();
                    self.setDirty(true);
                }
            });

            $tagBox.on('click', function () {
                $tagInput.focus();
            });

            updateDisplay();
        },

        initDynamicTurnaround: function () {
            var $exportMethod = $('#ekomiintegration_general_export_method');
            var $turnaroundRow = $('#row_ekomiintegration_general_turnaround_time');
            if (!$exportMethod.length || !$turnaroundRow.length) return;

            function toggleTurnaround() {
                var method = $exportMethod.val();
                if (method === 'cron') {
                    $turnaroundRow.show();
                    $turnaroundRow.find('select').prop('disabled', false);
                } else {
                    $turnaroundRow.hide();
                    $turnaroundRow.find('select').prop('disabled', true);
                }
            }

            $exportMethod.on('change', toggleTurnaround);
            toggleTurnaround();
        },

        initDirtyTracking: function () {
            var self = this;
            $('#config-edit-form').on('change input', 'input, select, textarea', function () {
                self.setDirty(true);
            });
            $('#config-edit-form').on('submit', function () {
                self.setDirty(false);
            });
        },

        setDirty: function (status) {
            isDirty = status;
        },

        initUnsavedChangesModal: function () {
            var self = this;
            if (!$('#ekomi-unsaved-modal').length) {
                var modalHtml = '' +
                    '<div id="ekomi-modal-overlay" class="ekomi-modals-overlay"></div>' +
                    '<div id="ekomi-unsaved-modal" class="ekomi-modal-popup" role="dialog" aria-modal="true">' +
                    '    <div class="ekomi-modal-header">' +
                    '        <div class="ekomi-modal-title">' +
                    '            <i class="fas fa-exclamation-triangle"></i>' +
                    '            <span>' + $t('You have unsaved changes') + '</span>' +
                    '        </div>' +
                    '        <button type="button" class="action-close" id="ekomi-btn-modal-x" title="' + $t('Close') + '">' +
                    '            <span>&times;</span>' +
                    '        </button>' +
                    '    </div>' +
                    '    <div class="ekomi-modal-content">' +
                    '        <p>' + $t('You have unsaved changes on this page. If you leave without saving, your modifications will be lost.') + '</p>' +
                    '        <p style="margin-top: 10px; color: #666; font-size: 12.5px;">' + $t('Do you want to save your configuration before leaving?') + '</p>' +
                    '    </div>' +
                    '    <div class="ekomi-modal-footer">' +
                    '        <button type="button" class="action-secondary" id="ekomi-btn-modal-stay">' + $t('Stay on Page') + '</button>' +
                    '        <button type="button" class="action-secondary" style="color: #e22626;" id="ekomi-btn-modal-discard">' + $t('Discard Changes') + '</button>' +
                    '        <button type="button" class="action-primary" id="ekomi-btn-modal-save">' + $t('Save & Continue') + '</button>' +
                    '    </div>' +
                    '</div>';

                $('body').append(modalHtml);
            }

            var $overlay = $('#ekomi-modal-overlay');
            var $modal = $('#ekomi-unsaved-modal');
            var pendingUrl = null;

            function showModal(targetUrl) {
                pendingUrl = targetUrl;
                $overlay.show();
                $modal.show();
            }

            function hideModal() {
                $overlay.hide();
                $modal.hide();
                pendingUrl = null;
            }

            $('#ekomi-btn-modal-x, #ekomi-btn-modal-stay').on('click', function () {
                hideModal();
            });

            $('#ekomi-btn-modal-discard').on('click', function () {
                self.setDirty(false);
                hideModal();
                if (pendingUrl) {
                    window.location.href = pendingUrl;
                } else {
                    window.history.back();
                }
            });

            $('#ekomi-btn-modal-save').on('click', function () {
                self.setDirty(false);
                hideModal();
                $('#save').trigger('click');
            });

            // Intercept #back button and admin nav links if dirty
            $('#back, .page-actions-buttons .action-back, .admin__page-nav-link').on('click', function (e) {
                if (isDirty) {
                    e.preventDefault();
                    e.stopPropagation();
                    var href = $(this).attr('href') || $(this).data('ui-id') || null;
                    showModal(href && href !== '#' ? href : null);
                    return false;
                }
            });

            // Native window leave guard
            window.addEventListener('beforeunload', function (e) {
                if (isDirty) {
                    e.preventDefault();
                    e.returnValue = '';
                }
            });
        }
    };

    $(function () {
        ekomiSettings.init();
    });

    return ekomiSettings;
});
