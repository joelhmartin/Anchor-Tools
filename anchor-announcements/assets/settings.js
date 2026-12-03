/**
 * Announcements > Settings: pick the email logo from the media library. Stores the
 * attachment id; the old typed-URL value is cleared once a logo is chosen or removed.
 */
(function ($) {
  'use strict';

  var cfg = window.ANCHOR_AA_SETTINGS || {};
  var frame;

  function show(url) {
    $('#aa-logo-preview').toggle(!!url).find('img').attr('src', url || '');
    $('#aa-logo-remove').toggle(!!url);
  }

  $(function () {
    $('#aa-logo-choose').on('click', function (e) {
      e.preventDefault();
      if (!frame) {
        frame = wp.media({ title: cfg.title, button: { text: cfg.button }, library: { type: 'image' }, multiple: false });
        frame.on('select', function () {
          var a = frame.state().get('selection').first().toJSON();
          $('#aa-logo_id').val(a.id);
          $('#aa-logo_url').val('');
          show(a.url);
          $('#aa-logo-choose').text(cfg.change || $('#aa-logo-choose').text());
        });
      }
      frame.open();
    });

    $('#aa-logo-remove').on('click', function (e) {
      e.preventDefault();
      $('#aa-logo_id').val('0');
      $('#aa-logo_url').val('');
      show('');
    });
  });
})(jQuery);
