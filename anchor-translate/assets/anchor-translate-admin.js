/**
 * Anchor Translate settings tab: a button with data-armed acts on the second click within five seconds.
 */
(function ($) {
    'use strict';

    var WAIT = 5000;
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
                disarm($button);
                $button.siblings('input[name="confirmed"]').val('1');
                return;
            }

            event.preventDefault();
            $button.data('label', $button.text()).text($button.data('armed'));
            $button.siblings('[aria-live]').text($button.data('armed'));
            $button.data('timer', setTimeout(function () {
                disarm($button);
            }, WAIT));
        });
})(jQuery);
