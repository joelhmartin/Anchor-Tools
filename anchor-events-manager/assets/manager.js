(function($){
  function toggleAllDay(){
    if($('#anchor_event_all_day').is(':checked')){
      $('.anchor-event-time-fields').hide();
    } else {
      $('.anchor-event-time-fields').show();
    }
  }

  function toggleVirtual(){
    $('#anchor-event-virtual-url').toggle($('#anchor_event_virtual').is(':checked'));
  }

  /**
   * A virtual event needs somewhere to send people.
   *
   * Deliberately NOT the `required` attribute. This field sits on one step of a
   * multi-step form, so it is usually off screen when Save is pressed, and the
   * browser refuses to submit a form with an invalid hidden control while
   * showing nothing — the button just stops working. Constraint validation also
   * runs before the submit event, so a handler cannot recover from it.
   *
   * Checking it here instead means the form can jump to the step holding the
   * field first, and then let the browser report against a control that is
   * actually visible.
   */
  function guardVirtualUrl(){
    var $url = $('[data-required-when-virtual]');
    if(!$url.length){ return; }
    $url.closest('form').on('submit', function(e){
      if(!$('#anchor_event_virtual').is(':checked')){ return; }
      if($.trim($url.val()) !== ''){ return; }
      e.preventDefault();
      var step = $url.closest('[data-step]').attr('data-step');
      if(step){ $('[data-step-nav="' + step + '"]').trigger('click'); }
      $('#anchor-event-virtual-url').show();
      $url[0].setCustomValidity('Add the link attendees will join at, or untick "Virtual event".');
      $url[0].reportValidity();
      $url.one('input', function(){ $url[0].setCustomValidity(''); });
    });
  }

  function currentMode(){
    return window.AnchorEventsRegistrationMode.effective(
      $('#anchor_event_external_signup').is(':checked'),
      $('#anchor_event_registration_mode').val()
    );
  }

  // Capacity, dates, waitlist, sold-out and price only mean something for a
  // registration taken here: shown when registration is on AND the event is
  // not using an external signup form.
  function toggleRegistration(){
    var on = $('#anchor_event_registration_enabled').is(':checked') && currentMode() !== 'external';
    $('.anchor-event-registration-fields').toggle(on);
  }

  function toggleRegistrationType(){
    var type = $('#anchor_event_registration_type').val();
    if(type === 'external'){
      $('#anchor-event-registration-url').show();
    } else {
      $('#anchor-event-registration-url').hide();
    }
  }

  // The mode comes from registration-mode.js (checkbox wins, then the select).
  // Task 1.3+1.4 metabox parity (Task 1.5): show/hide the type-dependent and
  // mode-dependent form sections. A container carries data-when-type="a b"
  // and/or data-when-mode="c d" (space-separated). No such attribute on a
  // container means "always shown" for that axis. A container with BOTH
  // attributes only shows when both match. Mirrors admin.js exactly so the
  // metabox and the front-end manager form behave identically.
  function applyConditionalVisibility(){
    var type = $('#anchor_event_type').val();
    var mode = currentMode();
    var rule = window.AnchorEventsRegistrationMode;

    $('.anchor-event-conditional').each(function(){
      var $el = $(this);
      var whenType = $el.attr('data-when-type');
      var typeMatches = !whenType || whenType.split(/\s+/).indexOf(type) !== -1;
      $el.toggle(typeMatches && rule.matches($el.attr('data-when-mode'), mode));
    });

    toggleRegistration();
  }

  // Session repeater (Sessions section, data-when-type="multisession").
  // Dependency-free jQuery: clone the hidden template row, re-index every
  // row's field names on add/remove so anchor_event_sessions[n][...] stays
  // contiguous. Mirrors admin.js's initSessionsRepeater() exactly.
  function initSessionsRepeater(){
    var $section = $('.anchor-event-sessions-table').closest('.anchor-event-conditional');
    if(!$section.length){ return; }
    var $rows = $section.find('.anchor-event-sessions-rows');
    var $template = $('#anchor-event-session-template');

    function reindexRows(){
      $rows.find('.anchor-event-session-row').each(function(i){
        // Includes select, not just input: each row also carries a
        // <select name="anchor_event_sessions[n][modality]"> (the
        // per-session stream-modality override). Missing it here left the
        // modality silently pinned to a stale row index after a removal —
        // matching admin.js's initSessionsRepeater() (Task 16 fixed that
        // surface; this one had drifted).
        $(this).find('input, select').each(function(){
          var name = $(this).attr('name');
          if(!name){ return; }
          name = name.replace(/anchor_event_sessions\[\d+\]/, 'anchor_event_sessions[' + i + ']');
          $(this).attr('name', name);
        });
      });
    }

    $section.on('click', '.anchor-event-session-add', function(e){
      e.preventDefault();
      var index = $rows.find('.anchor-event-session-row').length;
      var html = $template.html().replace(/__INDEX__/g, index);
      $rows.append(html);
    });

    $section.on('click', '.anchor-event-session-remove', function(e){
      e.preventDefault();
      $(this).closest('.anchor-event-session-row').remove();
      reindexRows();
    });
  }

  // Labels repeater (Labels section). Mirrors admin.js's initLabelsRepeater()
  // exactly: same clone-template-row idiom, same Caption enable/disable rule
  // (the caption is only meaningful for key="custom"). Unlike Sessions, this
  // section is NOT wrapped in .anchor-event-conditional — labels apply to every
  // event type — so the section is found by walking up to .anchor-event-section.
  function initLabelsRepeater(){
    var $section = $('.anchor-event-labels-table').closest('.anchor-event-section');
    if(!$section.length){ return; }
    var $rows = $section.find('.anchor-event-labels-rows');
    var $template = $('#anchor-event-label-template');

    function reindexRows(){
      $rows.find('.anchor-event-label-row').each(function(i){
        $(this).find('input, select').each(function(){
          var name = $(this).attr('name');
          if(!name){ return; }
          name = name.replace(/anchor_event_labels\[\d+\]/, 'anchor_event_labels[' + i + ']');
          $(this).attr('name', name);
        });
      });
    }

    function syncCaption($row){
      var isCustom = $row.find('.anchor-label-key').val() === 'custom';
      $row.find('.anchor-label-caption').prop('disabled', !isCustom);
      if(!isCustom){ $row.find('.anchor-label-caption').val(''); }
    }

    $section.on('click', '.anchor-event-label-add', function(e){
      e.preventDefault();
      var index = $rows.find('.anchor-event-label-row').length;
      var html = $template.html().replace(/__INDEX__/g, index);
      $rows.append(html);
      syncCaption($rows.find('.anchor-event-label-row').last());
    });

    $section.on('click', '.anchor-event-label-remove', function(e){
      e.preventDefault();
      $(this).closest('.anchor-event-label-row').remove();
      reindexRows();
    });

    $section.on('change', '.anchor-label-key', function(){
      syncCaption($(this).closest('.anchor-event-label-row'));
    });
  }

  // Offering-dates repeater (Offering Dates section, data-when-type="offering").
  // Task 2.3 front-end parity. The recurrence rule builder is admin-only (see
  // render_group_authoring_sections()'s $include_recurrence=false for this
  // form) — mirrors admin.js's initOfferingRepeater() exactly.
  function initOfferingRepeater(){
    var $section = $('.anchor-event-offering-table').closest('.anchor-event-conditional');
    if(!$section.length){ return; }
    var $rows = $section.find('.anchor-event-offering-rows');
    var $template = $('#anchor-event-offering-template');

    function reindexRows(){
      $rows.find('.anchor-event-offering-row').each(function(i){
        $(this).find('input').each(function(){
          var name = $(this).attr('name');
          if(!name){ return; }
          name = name.replace(/anchor_event_offering_dates\[\d+\]/, 'anchor_event_offering_dates[' + i + ']');
          $(this).attr('name', name);
        });
      });
    }

    $section.on('click', '.anchor-event-offering-add', function(e){
      e.preventDefault();
      var index = $rows.find('.anchor-event-offering-row').length;
      var html = $template.html().replace(/__INDEX__/g, index);
      $rows.append(html);
    });

    $section.on('click', '.anchor-event-offering-remove', function(e){
      e.preventDefault();
      $(this).closest('.anchor-event-offering-row').remove();
      reindexRows();
    });
  }

  function initThumbnailField(){
    var $field = $('.anchor-event-thumbnail-field');
    if(!$field.length || !window.wp || !wp.media){ return; }
    var $input = $field.find('#anchor_event_thumbnail_id');
    var $preview = $field.find('.anchor-event-thumbnail-preview');
    var $remove = $field.find('.anchor-event-thumbnail-remove');

    $field.on('click', '.anchor-event-thumbnail-select', function(e){
      e.preventDefault();
      var frame = wp.media({
        title: 'Select featured image',
        library: { type: 'image' },
        multiple: false,
        button: { text: 'Use this image' }
      });
      frame.on('select', function(){
        var att = frame.state().get('selection').first().toJSON();
        $input.val(att.id);
        var url = att.sizes && att.sizes.medium ? att.sizes.medium.url : att.url;
        $preview.html('<img src="'+url+'" alt="" />');
        $remove.prop('hidden', false);
      });
      frame.open();
    });

    $field.on('click', '.anchor-event-thumbnail-remove', function(e){
      e.preventDefault();
      $input.val('');
      $preview.empty();
      $remove.prop('hidden', true);
    });
  }

  function initGalleryField(){
    var $field = $('.anchor-event-manager-form .anchor-event-gallery-field');
    if(!$field.length || !window.wp || !wp.media){ return; }
    var $input = $field.find('#anchor_event_gallery');
    var $list = $field.find('.anchor-event-gallery-previews');

    function syncInput(){
      var ids = [];
      $list.children('li').each(function(){
        var id = parseInt($(this).data('id'), 10);
        if(id){ ids.push(id); }
      });
      $input.val(ids.join(','));
    }

    function addItem(id, thumb){
      var $li = $('<li/>').attr('data-id', id);
      $('<img/>').attr({ src: thumb, alt: '' }).appendTo($li);
      $('<button/>', {
        type: 'button',
        'class': 'anchor-event-gallery-remove',
        'aria-label': 'Remove image',
        html: (window.AnchorIcons && window.AnchorIcons['xmark']) || ''
      }).appendTo($li);
      $list.append($li);
    }

    if($.fn.sortable){
      $list.sortable({
        items: '> li',
        placeholder: 'anchor-event-gallery-placeholder',
        tolerance: 'pointer',
        forcePlaceholderSize: true,
        update: syncInput
      });
    }

    $field.on('click', '.anchor-event-gallery-add', function(e){
      e.preventDefault();
      var currentIds = ($input.val() || '').split(',').map(function(v){ return parseInt(v, 10); }).filter(Boolean);
      var frame = wp.media({
        title: 'Select or upload images',
        library: { type: 'image' },
        multiple: 'add',
        button: { text: 'Use these images' }
      });
      frame.on('open', function(){
        var selection = frame.state().get('selection');
        currentIds.forEach(function(id){
          var attachment = wp.media.attachment(id);
          attachment.fetch();
          selection.add([ attachment ]);
        });
      });
      frame.on('select', function(){
        var selection = frame.state().get('selection').toJSON();
        $list.empty();
        selection.forEach(function(att){
          var thumb = att.sizes && att.sizes.thumbnail ? att.sizes.thumbnail.url : att.url;
          addItem(att.id, thumb);
        });
        syncInput();
      });
      frame.open();
    });

    $field.on('click', '.anchor-event-gallery-remove', function(e){
      e.preventDefault();
      $(this).closest('li').remove();
      syncInput();
    });

    $field.on('click', '.anchor-event-gallery-clear', function(e){
      e.preventDefault();
      if(!armed($(this), 'Click again to clear')){ return; }
      $list.empty();
      syncInput();
    });
  }

  // Any control carrying data-confirm asks first — the event delete link, the
  // roster cancel link, and anything added later.
  // Attendee-question repeater. Mirrors the labels repeater: clone the template,
  // rewrite __INDEX__, and renumber name attributes after a removal so the posted
  // array has no gaps.
  function initQuestionsRepeater(){
    var wrap = $('.anchor-event-questions');
    if(!wrap.length){ return; }
    var rows = wrap.find('.anchor-event-questions-rows');
    var tpl  = $('#anchor-event-question-template');

    wrap.on('click', '.anchor-event-question-add', function(e){
      e.preventDefault();
      var i = rows.find('.anchor-event-question-row').length;
      rows.append(tpl.html().replace(/__INDEX__/g, i));
      toggleChoices(rows.find('.anchor-event-question-row').last());
    });

    wrap.on('click', '.anchor-event-question-remove', function(e){
      e.preventDefault();
      $(this).closest('.anchor-event-question-row').remove();
      rows.find('.anchor-event-question-row').each(function(i){
        $(this).find('input, select, textarea').each(function(){
          var n = $(this).attr('name');
          if(n){ $(this).attr('name', n.replace(/anchor_event_questions\[\d+\]/, 'anchor_event_questions[' + i + ']')); }
        });
      });
    });

    // "Choices" only means anything for a select.
    function toggleChoices(row){
      var qtype = row.find('.anchor-question-type').val();
      var isSelect = qtype === 'select' || qtype === 'multiselect';
      row.find('textarea[name*="[options]"]').prop('disabled', !isSelect).toggle(isSelect);
    }
    wrap.on('change', '.anchor-question-type', function(){ toggleChoices($(this).closest('.anchor-event-question-row')); });
    rows.find('.anchor-event-question-row').each(function(){ toggleChoices($(this)); });
  }

  // Arm-then-confirm, never a native dialog: the first click relabels the
  // control "Click again to confirm" for 4 seconds; a second click inside that
  // window goes through. Returns true when this click should proceed.
  function armed($el, label){
    var until = $el.data('armedUntil');
    if(until && Date.now() < until){
      window.clearTimeout($el.data('armedTimer'));
      $el.removeData('armedUntil').removeClass('is-armed').html($el.data('armedOriginal'));
      return true;
    }
    // innerHTML, not text(): a control's own markup (an icon, a <strong>)
    // must come back intact after the armed label.
    if(!$el.data('armedOriginal')){ $el.data('armedOriginal', $el.html()); }
    $el.text(label).addClass('is-armed').data('armedUntil', Date.now() + 4000);
    window.clearTimeout($el.data('armedTimer'));
    $el.data('armedTimer', window.setTimeout(function(){
      $el.removeData('armedUntil').removeClass('is-armed').html($el.data('armedOriginal'));
    }, 4000));
    return false;
  }

  function initConfirms(){
    $(document).on('click', '[data-confirm]', function(e){
      // data-confirm still names what is being confirmed (screen readers get it
      // as the title); the visible prompt is the armed label.
      var $el = $(this);
      if(!$el.attr('title')){ $el.attr('title', $el.data('confirm') || ''); }
      if(!armed($el, 'Click again to confirm')){ e.preventDefault(); e.stopImmediatePropagation(); }
    });
  }

  $(document).ready(function(){
    toggleAllDay();
    toggleVirtual();
    toggleRegistration();
    toggleRegistrationType();
    initThumbnailField();
    initGalleryField();
    initSessionsRepeater();
    initLabelsRepeater();
    initOfferingRepeater();
    initQuestionsRepeater();
    initConfirms();
    applyConditionalVisibility();

    $('#anchor_event_all_day').on('change', toggleAllDay);
    $('#anchor_event_virtual').on('change', toggleVirtual);
    guardVirtualUrl();
    $('#anchor_event_registration_enabled').on('change', toggleRegistration);
    $('#anchor_event_registration_type').on('change', toggleRegistrationType);
    $('#anchor_event_type, #anchor_event_registration_mode, #anchor_event_external_signup').on('change', applyConditionalVisibility);
  });
})(jQuery);
