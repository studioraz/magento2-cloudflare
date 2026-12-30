define(['jquery', 'mage/translate', 'Magento_Ui/js/modal/confirm'], function ($, $t, confirm) {
    'use strict';

    return function (config, element) {
        var summary = $(element),
            form = summary.closest('form'),
            zoneField = form.find('.sr-cloudflare-worker'),
            zoneFeedback = zoneField.find('[data-role="zone-feedback"]'),
            table = zoneField.find('[data-role="zones"]'),
            selection = zoneField.find('[data-role="zone-selection"]'),
            selectAll = table.find('[data-role="select-all-zones"]'),
            savedSelection = selection.val(),
            feedback = summary.find('[data-role="feedback"]'),
            details = summary.find('[data-role="deployment-details"]'),
            message = summary.find('[data-role="deployment-message"]'),
            buttons = summary.find('button[data-action]'),
            deleteButton = buttons.filter('[data-action="delete"]'),
            deployButton = buttons.filter('[data-action="deploy"]'),
            verifyButton = form.find('[data-action="verify"]'),
            verification = $('#sr-cloudflare-credentials-result'),
            account = $('#srcloudflare_cache_account_id'),
            token = $('#srcloudflare_cache_api_token'),
            workerName = $('#srcloudflare_worker_name'),
            deleteTarget = {
                account_id: (account.val() || '').trim().toLowerCase(),
                worker_name: (workerName.val() || '').trim()
            },
            statusRequest,
            verificationRequest,
            previewShown = false,
            zonesReady = false,
            canDelete = false,
            canDeploy = false,
            busy = false,
            credentialsChanged = false;

        // Keep Magento's field tooltip beside Select All.
        zoneField.siblings('.tooltip').insertAfter(selectAll.closest('label'));

        function request(action, data) {
            var target = {forget: zoneField, verify: verifyButton}[action] || summary;

            return $.ajax({
                url: target.data(action + '-url'),
                method: 'POST',
                dataType: 'json',
                data: $.extend({form_key: window.FORM_KEY}, data)
            });
        }

        function updateButtons() {
            var pending = busy || !!verificationRequest,
                unsaved = credentialsChanged || selection.val() !== savedSelection;

            verifyButton.prop('disabled', pending);
            deleteButton.prop('disabled', pending || !canDelete || credentialsChanged);
            deployButton.prop('disabled', pending || !canDeploy || !zonesReady || unsaved);
            table.find('[data-role="forget-zone"]').prop('disabled', pending || unsaved);
        }

        function showZones(zones, unavailableZoneIds) {
            var body = table.find('tbody').empty(),
                zoneIds = Object.keys(zones),
                value = selection.val(),
                all = value === 'all',
                selected = all || value === 'none' ? [] : value.split(',');

            zonesReady = zoneIds.length > 0 && !unavailableZoneIds.length;
            zoneIds.forEach(function (id) {
                var checkbox = $('<input type="checkbox" data-role="select-zone">')
                    .val(id)
                    .attr('aria-label', $t('Select zone %1').replace('%1', zones[id]))
                    .prop('checked', all || selected.indexOf(id) !== -1)
                    .prop('disabled', selection.prop('disabled'));

                $('<tr>').append($('<td>').append(checkbox), $('<td>').text(id), $('<td>').text(zones[id]))
                    .appendTo(body);
            });
            unavailableZoneIds.forEach(function (id) {
                var forget = $('<button type="button" class="action-default" data-role="forget-zone">')
                    .data('zone-id', id)
                    .text($t('Forget deleted zone'))
                    .attr('aria-label', $t('Forget deleted zone %1').replace('%1', id));

                $('<tr>').append($('<td>'), $('<td>').text(id), $('<td>').text($t('Unavailable') + ' ').append(forget))
                    .appendTo(body);
            });
            updateSelectAll();
            updateButtons();
            table.prop('hidden', !zoneIds.length && !unavailableZoneIds.length);
        }

        function updateSelectAll() {
            var checkboxes = table.find('[data-role="select-zone"]'),
                checked = checkboxes.filter(':checked').length;

            selectAll.prop('checked', checkboxes.length > 0 && checked === checkboxes.length)
                .prop('indeterminate', checked > 0 && checked < checkboxes.length)
                .prop('disabled', selection.prop('disabled') || checkboxes.length === 0);
        }

        table.on('change', '[data-role="select-all-zones"], [data-role="select-zone"]', function () {
            var checkboxes = table.find('[data-role="select-zone"]'),
                selected;

            if (this === selectAll[0]) {
                checkboxes.prop('checked', this.checked);
            }
            selected = checkboxes.filter(':checked').map(function () {
                return this.value;
            }).get();
            selection.val(selected.length === checkboxes.length ? 'all' : (selected.join(',') || 'none'));
            updateSelectAll();
            updateButtons();
            feedback.empty();
            zoneFeedback.text(selection.val() === savedSelection ? '' : $t('Click Save Config to save the zone selection.'));
        });

        function showConfigurationStatus(state) {
            var labels = {
                    loading: $t('Checking…'),
                    not_configured: $t('Not Configured'),
                    unsaved: $t('Unsaved Changes'),
                    current: $t('Up to Date'),
                    required: $t('Redeployment Required'),
                    incomplete: $t('Deployment Incomplete'),
                    unverified: $t('Not Verified'),
                    inactive: $t('No Zones Selected'),
                    not_deployed: $t('Not Deployed')
                },
                hints = {
                    required: deployButton.length
                        ? $t('Click Start Deploy to apply the saved changes to the selected zones.')
                        : $t('Switch to Default Config and click Start Deploy to apply the saved changes to the selected zones.'),
                    incomplete: $t('The last operation did not finish. Resolve any errors and retry the operation.'),
                    unverified: $t('Magento cannot confirm that the active Worker version matches the saved settings.')
                };

            if (state === 'current' || state === 'inactive' || state === 'not_deployed') {
                $('[data-role="sr-cloudflare-redeploy"]').closest('.message-warning').remove();
            }
            if (!labels[state]) {
                state = 'unverified';
            }
            summary.find('[data-role="configuration-status"]').attr('data-state', state).text(labels[state]);
            summary.find('[data-role="configuration-hint"]').text(hints[state] || '');
        }

        function updateSummary(response) {
            if (response.cacheEngine) {
                summary.find('[data-role="cache-engine"]').text(response.cacheEngine);
                summary.find('[data-role="cache-ttl"]').text($t('%1 seconds').replace('%1', response.cacheTtl));
                summary.find('[data-role="cache-status"]')
                    .attr('data-state', response.cacheActive ? 'active' : 'inactive')
                    .text(response.cacheActive ? $t('Active') : $t('Inactive'));
            }
            showConfigurationStatus(response.configurationStatus);
        }

        function refreshDeployment() {
            if (statusRequest) {
                statusRequest.abort();
            }
            canDelete = false;
            canDeploy = false;
            updateButtons();
            details.prop('hidden', true);
            showConfigurationStatus('loading');
            message.text($t('Loading deployment status…'));
            statusRequest = request('status').done(function (response) {
                var deployment = response.deployment,
                    versions;

                updateSummary(response);
                canDelete = response.canDelete === true && !!deleteTarget.account_id && !!deleteTarget.worker_name;
                canDeploy = response.canDeploy === true;
                updateButtons();
                if (zoneField.length && !previewShown) {
                    if (response.zones) {
                        showZones(response.zones, response.unavailableZoneIds || []);
                    }
                    if (response.zoneError || !response.zones || !Object.keys(response.zones).length) {
                        zoneFeedback.text(response.zoneError || $t('Click Validate Credentials under API Token to load the zones.'));
                    }
                }
                if (response.configurationStatus === 'not_configured') {
                    message.text($t('Save the Cloudflare Account ID and API token in Default Config.'));
                    return;
                }
                if (response.error || !deployment) {
                    message.text(response.error || $t('Worker has not been deployed yet.'));
                    return;
                }

                versions = summary.find('[data-role="versions"]').empty();
                deployment.versions.forEach(function (id) {
                    var row = $('<div>').append($('<code>').text(id.slice(0, 8)).attr('title', id));

                    if (navigator.clipboard) {
                        $('<button type="button" class="action-default">')
                            .text($t('Copy Version ID'))
                            .on('click', function () {
                                navigator.clipboard.writeText(id).catch(function () {
                                    feedback.text($t('Could not copy the Version ID.'));
                                });
                            }).appendTo(row);
                    }
                    row.appendTo(versions);
                });
                summary.find('[data-role="deployed"]').text(new Date(deployment.deployedAt).toLocaleString(undefined, {
                    year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit',
                    second: '2-digit', timeZoneName: 'short'
                }));
                message.empty();
                details.prop('hidden', false);
            }).fail(function (xhr, state) {
                if (state !== 'abort') {
                    showConfigurationStatus('unverified');
                    message.text($t('Could not load deployment status from Cloudflare.'));
                }
            });
        }

        account.add(token).on('input change', function () {
            if (verificationRequest) {
                verificationRequest.abort();
            }
            verification.empty().removeAttr('data-state');
            previewShown = false;
            table.prop('hidden', true);
            zoneFeedback.text($t('Click Validate Credentials under API Token to load the zones.'));
        });

        account.add(token).add(workerName).on('input change', function () {
            credentialsChanged = true;
            updateButtons();
            if (statusRequest) {
                statusRequest.abort();
            }
            details.prop('hidden', true);
            feedback.empty();
            message.text($t('Click Save Config to use the updated settings.'));
            showConfigurationStatus('unsaved');
        });

        verifyButton.on('click', function () {
            var accountId = account.val().trim(),
                apiToken = token.val();

            if (busy || verificationRequest) {
                return;
            }
            if (!/^[a-f0-9]{32}$/i.test(accountId)) {
                verification.attr('data-state', 'error').text($t('Enter a valid Cloudflare Account ID.'));
                return;
            }
            if (!apiToken.trim()) {
                verification.attr('data-state', 'error').text($t('Enter a Cloudflare API token.'));
                return;
            }
            verification.attr('data-state', 'pending').text($t('Checking credentials…'));
            verificationRequest = request('verify', {account_id: accountId, api_token: apiToken});
            updateButtons();
            verificationRequest.done(function (response) {
                var count, result;

                if (response.error || !response.zones) {
                    verification.attr('data-state', 'error').text(response.error || $t('Could not validate credentials.'));
                    return;
                }
                previewShown = true;
                zoneFeedback.empty();
                showZones(response.zones, response.unavailableZoneIds || []);
                count = Object.keys(response.zones).length;
                if (!count) {
                    verification.attr('data-state', 'warning').text(
                        $t('The token is active, but no zones are accessible. Check the Account ID and Zone Read permission.')
                    );
                    return;
                }
                result = count === 1 ? $t('Credentials valid. 1 accessible zone.') :
                    $t('Credentials valid. %1 accessible zones.').replace('%1', count);
                if (!zonesReady) {
                    verification.attr('data-state', 'warning').text(
                        $t('The token is active, but some saved zones are unavailable. Review Worker Zones before deploying.')
                    );
                } else {
                    verification.attr('data-state', 'success').text(result);
                }
                if (selection.val() !== savedSelection || credentialsChanged) {
                    zoneFeedback.text($t('Review the zone selection and click Save Config before deploying.'));
                }
            }).fail(function (xhr, state) {
                if (state !== 'abort') {
                    verification.attr('data-state', 'error').text($t('Could not validate credentials. Please try again.'));
                }
            }).always(function () {
                verificationRequest = null;
                updateButtons();
            });
        });

        function runAction(action, data) {
            var result = action === 'forget' ? zoneFeedback : feedback;

            if (busy || verificationRequest || credentialsChanged) {
                return;
            }
            if (action !== 'delete' && selection.val() !== savedSelection) {
                result.text($t('Click Save Config to save the zone selection.'));
                return;
            }
            if ((action === 'delete' && !canDelete) || (action === 'deploy' && (!canDeploy || !zonesReady))) {
                return;
            }
            if (statusRequest) {
                statusRequest.abort();
            }
            previewShown = false;
            busy = true;
            updateButtons();
            result.text($t('Contacting Cloudflare…'));
            request(action, data).done(function (response) {
                var results = response.results || {},
                    messages = [response.error || response.message || $t('Operation completed.')];

                if (credentialsChanged) {
                    return;
                }
                if (action === 'forget' && response.selection) {
                    savedSelection = response.selection;
                    selection.val(savedSelection);
                    canDeploy = false;
                }
                if (response.zones) {
                    zoneFeedback.empty();
                    showZones(response.zones, response.unavailableZoneIds || []);
                }
                Object.keys(results).forEach(function (domain) {
                    messages.push(domain + ' — ' + results[domain]);
                });
                result.empty();
                messages.forEach(function (item) {
                    $('<div>').text(item).appendTo(result);
                });
            }).fail(function () {
                result.text($t('The Cloudflare operation could not be completed.'));
            }).always(function () {
                busy = false;
                if (!credentialsChanged) {
                    refreshDeployment();
                } else {
                    updateButtons();
                }
            });
        }

        table.on('click', '[data-role="forget-zone"]', function () {
            var zoneId = $(this).data('zone-id');

            confirm({
                title: $t('Forget deleted zone'),
                content: $t('Confirm that zone %1 was deleted in Cloudflare. Magento will remove its saved configuration and skip its pending purges.')
                    .replace('%1', $('<span>').text(zoneId).html()),
                actions: {
                    confirm: function () {
                        runAction('forget', {account_id: deleteTarget.account_id, zone_id: zoneId, confirmed: '1'});
                    }
                }
            });
        });

        buttons.on('click', function () {
            var action = $(this).data('action');

            if (action !== 'delete') {
                runAction(action);
                return;
            }

            confirm({
                title: $t('Delete Worker'),
                content: $t('Delete Worker "%1" and its Magento-managed routes?')
                    .replace('%1', $('<span>').text(deleteTarget.worker_name).html()) + ' '
                    + $t('Manually configured routes will also stop invoking this Worker. If Magento uses Cloudflare CDN, it will switch to Varnish.'),
                actions: {
                    confirm: function () {
                        runAction('delete', deleteTarget);
                    }
                }
            });
        });

        refreshDeployment();
    };
});
