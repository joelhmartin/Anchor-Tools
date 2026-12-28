/**
 * Anchor Translate settings tab: a button with data-armed acts on a second, separate click within five seconds.
 * A double-click or a held-down key is one decision, not two.
 */
(function ($) {
    'use strict';

    var WAIT = 5000;
    var TOO_SOON = 600;
    var SELECTOR = '.at-action button[data-armed]';

    function disarm($button) {
        clearTimeout($button.data('timer'));
        $button.removeData('timer').text($button.data('label'));
        $button.siblings('[aria-live]').text('');
    }

    $(document)
        // A held Enter key must not count as the second click.
        .on('keydown', SELECTOR, function (event) {
            if (event.originalEvent.repeat) {
                event.preventDefault();
            }
        })
        .on('click', SELECTOR, function (event) {
            var $button = $(this);

            if ($button.data('timer')) {
                // detail counts the clicks of a double-click; it is 0 for the keyboard.
                if (event.originalEvent.detail > 1 || Date.now() - $button.data('armedAt') < TOO_SOON) {
                    event.preventDefault();
                    return;
                }
                disarm($button);
                $button.siblings('input[name="confirmed"]').val('1');
                return;
            }

            event.preventDefault();
            $button.data('label', $button.text()).text($button.data('armed'));
            $button.siblings('[aria-live]').text($button.data('armed'));
            $button.data('armedAt', Date.now());
            $button.data('timer', setTimeout(function () {
                disarm($button);
            }, WAIT));
        });
})(jQuery);
