/*
 * The Contact Search / Contact Send Event / Contact Send Subevent rows of the settings modal (the ajax action is the input's data-test-action): the URL input (col-9), the "Testar" button (col-2) and a status badge (col-1). Integration
 * marks the input with data-onload-callback="maisaMirrorContactSearchTest" and this rebuilds its row once the modal is up. The badge is the
 * icon badge of Assets/css/badges.css (twin of the n8n-dispatch one): a bare question mark (the icon has no circle; the badge is the common one) that opens on hover; testing = orange
 * + refresh; error = red + X; success = green + check. The button stays disabled while the test runs. The texts are data attributes of the input.
 */
(function (root) {
    'use strict';

    var STATES = {
        idle:    {color: 'gray',   icon: 'ri-question-mark'},
        testing: {color: 'orange', icon: 'ri-refresh-line ri-spin'},
        error:   {color: 'red',    icon: 'ri-close-line'},
        success: {color: 'green',  icon: 'ri-check-line'}
    };

    function paint($, $badge, state, text) {
        var def = STATES[state];

        $badge.attr({'data-state': state, title: text, 'aria-label': text})
            .attr('class', 'mp-badge badge-icon badge-md maisamirror-test-badge badge-' + def.color)
            .empty()
            .append($('<i aria-hidden="true"></i>').addClass(def.icon))
            .append($('<span class="badge-text"></span>').text(text));
    }

    function build($, element, Mautic) {
        var $input = $(element);

        if ($input.closest('.maisamirror-test-row').length) { return; }

        var text = function (name) { return $input.attr('data-text-' + name) || name; };
        var $button = $('<button type="button" class="btn btn-primary"></button>').text(text('button'));
        var $badge = $('<span></span>');
        var $row = $('<div class="row maisamirror-test-row"></div>');
        var $alert = $('<div class="alert alert-danger maisamirror-test-alert" role="alert" style="display:none"></div>');

        $input.before($row);
        $row.append($('<div class="col-sm-9"></div>').append($input))
            .append($('<div class="col-sm-2"></div>').append($button))
            .append($('<div class="col-sm-1"></div>').append($badge));
        $row.after($alert);
        paint($, $badge, 'idle', text('button'));

        // one-line danger alert under the field: the title (Erro) and the message the endpoint answered
        function showError(title, message) {
            $alert.empty().append($('<strong></strong>').text(title)).append(document.createTextNode(message ? ' ' + message : '')).attr('title', message).show();
        }

        $button.on('click', function () {
            var form = $input.closest('form');
            var value = function (name) { return form.find('[name$="[apiKeys][' + name + ']"]').val() || ''; };

            $button.prop('disabled', true);
            $alert.hide().empty();
            paint($, $badge, 'testing', text('testing'));

            $.ajax({
                url: (window.mauticAjaxUrl || '') + '?action=plugin:MauticMaisaMirror:' + ($input.attr('data-test-action') || 'testContactSearch'),
                type: 'POST',
                dataType: 'json',
                data: {
                    url: $input.val(), alias: $input.val(), company_alias: value('company_field_alias'), header_name: value('header_name'), header_auth: value('header_auth')
                },
                success: function (response) {
                    // neutral = nothing to check (empty field): gray badge, no error
                    if (response && response.success && response.neutral) {
                        paint($, $badge, 'idle', text('empty'));
                        return;
                    }
                    var ok = !!(response && response.success && response.ok);
                    paint($, $badge, ok ? 'success' : 'error', text(ok ? 'success' : 'error'));
                    if (!ok) { showError(text('error'), response && response.message ? response.message : ''); }
                },
                error: function () {
                    paint($, $badge, 'error', text('error'));
                    showError(text('error'), text('failed'));
                },
                complete: function () {
                    $button.prop('disabled', false);
                }
            });
        });
    }

    function install($, Mautic) {
        if (!$ || !Mautic) { return; }
        Mautic.maisaMirrorContactSearchTest = function (element) { build($, element, Mautic); };
    }

    var api = {install: install, build: build};

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    } else {
        root.mauticMaisaMirrorContactSearchTestApi = api;
    }
})(typeof window !== 'undefined' ? window : this);
