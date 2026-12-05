(function () {
  var root = document.documentElement;

  var AppLog = {
    listeners: [],
    subscribe: function (fn) {
      this.listeners.push(fn);
      return function () {
        AppLog.listeners = AppLog.listeners.filter(function (item) { return item !== fn; });
      };
    },
    publish: function (event) {
      this.listeners.forEach(function (fn) {
        try { fn(event); } catch (err) {}
      });
    },
    write: function (topic, message, context, level, persist) {
      var event = {
        id: 'js-' + Date.now() + '-' + Math.random().toString(16).slice(2),
        ts: Date.now() / 1000,
        topic: topic || 'ui',
        message: message || '',
        level: level || 'info',
        context: context && typeof context === 'object' ? context : {}
      };
      this.publish(event);
      if (persist && AppLog.writeUrl) {
        fetch(AppLog.writeUrl, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          credentials: 'same-origin',
          body: JSON.stringify({
            topic: event.topic,
            message: event.message,
            level: event.level,
            context: event.context
          })
        }).catch(function () {});
      }
    }
  };
  window.AppLog = AppLog;

  function bindTitleSearch(input, applyFn) {
    if (!input) return;
    var clear = document.querySelector('[data-search-clear]');

    function syncClear() {
      if (!clear) return;
      clear.hidden = input.value === '';
    }

    // Hint text lives on the input. Assigning it here used to put the old
    // hint back when a cached script ran after the page was drawn.
    input.addEventListener('search', function () {
      applyFn();
      input.blur();
    });
    input.addEventListener('keydown', function (event) {
      if (event.key !== 'Enter') return;
      event.preventDefault();
      applyFn();
      input.blur();
    });
    input.addEventListener('input', function () {
      syncClear();
      if (input.value.trim() === '') applyFn();
    });

    if (clear) {
      clear.addEventListener('click', function (event) {
        event.preventDefault();
        input.value = '';
        syncClear();
        applyFn();
        input.focus();
      });
    }
    syncClear();
  }

  function pref() {
    return root.getAttribute('data-theme-pref') || 'auto';
  }

  function resolve(value) {
    if (value === 'light' || value === 'dark') return value;
    return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
  }

  function apply(value) {
    var resolved = resolve(value);
    root.setAttribute('data-theme', resolved);
    root.setAttribute('data-theme-pref', value);
    try {
      localStorage.setItem('media_theme', value);
    } catch (e) {}
    document.cookie = 'media_theme=' + encodeURIComponent(value) + ';path=/;max-age=31536000;SameSite=Lax';
    var meta = document.querySelector('meta[name="theme-color"]');
    if (meta) meta.setAttribute('content', resolved === 'dark' ? '#2c2c31' : '#ffffff');
    document.querySelectorAll('[data-theme-set]').forEach(function (btn) {
      var on = btn.getAttribute('data-theme-set') === value;
      btn.classList.toggle('is-active', on);
      btn.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
  }

  document.querySelectorAll('[data-theme-set]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      apply(btn.getAttribute('data-theme-set') || 'auto');
    });
  });

  var media = window.matchMedia('(prefers-color-scheme: dark)');
  if (media.addEventListener) {
    media.addEventListener('change', function () {
      if (pref() === 'auto') apply('auto');
    });
  }

  apply(pref());

  document.querySelectorAll('[data-menu]').forEach(function (menu) {
    var btn = menu.querySelector('[data-menu-btn]');
    var panel = menu.querySelector('[data-menu-panel]');
    if (!btn || !panel) return;

    function setOpen(open) {
      panel.hidden = !open;
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      btn.classList.toggle('is-active', open);
    }

    btn.addEventListener('click', function (event) {
      event.stopPropagation();
      setOpen(panel.hidden);
    });
    document.addEventListener('click', function (event) {
      if (!panel.hidden && !menu.contains(event.target)) {
        setOpen(false);
      }
    });
  });

  function genreRow(name) {
    var row = document.createElement('li');
    row.className = 'genre-edit-row';
    row.setAttribute('data-genre-row', '');
    var hidden = document.createElement('input');
    hidden.type = 'hidden';
    hidden.name = 'genres[]';
    hidden.value = name;
    var primary = document.createElement('label');
    primary.className = 'genre-primary';
    var radio = document.createElement('input');
    radio.type = 'radio';
    radio.name = 'primary_genre';
    radio.value = name;
    radio.setAttribute('aria-label', 'Primary genre ' + name);
    var word = document.createElement('span');
    word.textContent = 'Primary';
    primary.appendChild(radio);
    primary.appendChild(word);
    var label = document.createElement('span');
    label.className = 'genre-edit-label';
    label.textContent = name;
    var remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'btn btn-ghost';
    remove.setAttribute('data-remove-genre', '');
    remove.setAttribute('aria-label', 'Remove ' + name);
    remove.textContent = 'Remove';
    row.appendChild(hidden);
    row.appendChild(primary);
    row.appendChild(label);
    row.appendChild(remove);
    return row;
  }

  function syncGenrePrimary() {
    var list = document.querySelector('[data-genre-list]');
    if (!list) return;
    var rows = list.querySelectorAll('[data-genre-row]');
    for (var i = 0; i < rows.length; i++) {
      var radio = rows[i].querySelector('input[name="primary_genre"]');
      rows[i].classList.toggle('is-primary', !!(radio && radio.checked));
    }
  }

  var knownGenres = [];
  var knownNode = document.getElementById('known-genres');
  if (knownNode) {
    try {
      var parsedGenres = JSON.parse(knownNode.textContent || '[]');
      if (parsedGenres && parsedGenres.length) knownGenres = parsedGenres;
    } catch (err) {}
  }

  var genreNew = document.querySelector('[data-genre-new]');
  var genrePopup = null;
  var genreActive = 0;
  var genrePlaceTimer = 0;
  var genrePlaceStamp = '';
  var genrePlaceStarted = 0;
  var genreStampSince = 0;
  var genreFocusAt = 0;

  function hideGenreSuggest() {
    if (genrePlaceTimer) {
      clearTimeout(genrePlaceTimer);
      genrePlaceTimer = 0;
    }
    if (!genrePopup) return;
    genrePopup.hidden = true;
    genrePopup.style.visibility = '';
    genrePopup.innerHTML = '';
    if (genreNew) {
      genreNew.setAttribute('aria-expanded', 'false');
      genreNew.removeAttribute('aria-activedescendant');
    }
  }

  function genreIos() {
    var ua = navigator.userAgent || '';
    var platform = navigator.platform || '';
    var points = navigator.maxTouchPoints || 0;
    return /iPad|iPhone|iPod/.test(ua) || (platform === 'MacIntel' && points > 1);
  }

  function genreCaretBox(input) {
    var style = window.getComputedStyle(input);
    var mirror = document.createElement('span');
    mirror.style.position = 'absolute';
    mirror.style.left = '-9999px';
    mirror.style.top = '0';
    mirror.style.whiteSpace = 'pre';
    mirror.style.font = style.font;
    mirror.style.letterSpacing = style.letterSpacing;
    var index = input.selectionStart;
    if (index == null || index < 0) index = input.value.length;
    mirror.textContent = input.value.slice(0, index);
    document.body.appendChild(mirror);
    var width = mirror.getBoundingClientRect().width;
    document.body.removeChild(mirror);
    var rect = input.getBoundingClientRect();
    var padLeft = parseFloat(style.paddingLeft) || 0;
    var borderLeft = parseFloat(style.borderLeftWidth) || 0;
    var fontSize = parseFloat(style.fontSize) || 16;
    return {
      x: rect.left + borderLeft + padLeft + width - (input.scrollLeft || 0),
      y: rect.top + (rect.height / 2) + (fontSize * 0.55)
    };
  }

  function placeGenreSuggest() {
    if (!genrePopup || !genreNew || genrePopup.hidden) return;
    var box = genreCaretBox(genreNew);
    genrePopup.style.left = '0px';
    genrePopup.style.top = '0px';
    var width = genrePopup.offsetWidth;
    var height = genrePopup.offsetHeight;
    var x = box.x;
    var maxLeft = window.innerWidth - width - 8;
    if (x > maxLeft) x = maxLeft;
    if (x < 8) x = 8;
    var y = box.y + 2;
    if (y + height > window.innerHeight - 8) y = Math.max(8, box.y - height - 6);
    genrePopup.style.left = x + 'px';
    genrePopup.style.top = y + 'px';
  }

  function genreViewportStamp() {
    var vv = window.visualViewport;
    var top = 0;
    var height = 0;
    var offset = 0;
    var viewHeight = 0;
    if (genreNew) {
      var rect = genreNew.getBoundingClientRect();
      top = Math.round(rect.top);
      height = Math.round(rect.height);
    }
    if (vv) {
      offset = Math.round(vv.offsetTop || 0);
      viewHeight = Math.round(vv.height || 0);
    }
    return offset + '|' + viewHeight + '|' + top + '|' + height;
  }

  // iOS slides the field after the keyboard opens. The first measurement is taken
  // during that slide, so the list stays hidden until the field stops moving.
  function settleGenreSuggest() {
    if (!genrePopup || genrePopup.hidden) return;
    var stamp = genreViewportStamp();
    var now = Date.now();
    if (stamp !== genrePlaceStamp) {
      genrePlaceStamp = stamp;
      genreStampSince = now;
    }
    placeGenreSuggest();
    var elapsed = now - genrePlaceStarted;
    var stableFor = now - genreStampSince;
    if (elapsed > 480 || stableFor > 140) {
      genrePopup.style.visibility = '';
      genrePlaceTimer = 0;
      return;
    }
    genrePlaceTimer = setTimeout(settleGenreSuggest, 40);
  }

  function openGenreSuggestPlace() {
    if (genrePlaceTimer) {
      clearTimeout(genrePlaceTimer);
      genrePlaceTimer = 0;
    }
    var keyboardOpening = genreIos() && genreFocusAt && (Date.now() - genreFocusAt) < 700;
    if (!keyboardOpening) {
      genrePopup.style.visibility = '';
      placeGenreSuggest();
      return;
    }
    genrePopup.style.visibility = 'hidden';
    genrePlaceStamp = '';
    genreStampSince = Date.now();
    genrePlaceStarted = genreStampSince;
    settleGenreSuggest();
  }

  function setGenreActive(index) {
    if (!genrePopup) return;
    var buttons = genrePopup.querySelectorAll('button');
    if (!buttons.length) return;
    if (index < 0) index = buttons.length - 1;
    if (index >= buttons.length) index = 0;
    genreActive = index;
    for (var i = 0; i < buttons.length; i++) {
      var on = i === index;
      buttons[i].classList.toggle('is-active', on);
      if (on) {
        buttons[i].setAttribute('aria-selected', 'true');
        if (genreNew) genreNew.setAttribute('aria-activedescendant', buttons[i].id);
      } else {
        buttons[i].removeAttribute('aria-selected');
      }
    }
  }

  function genreMatches(prefix) {
    var typed = prefix.trim().toLowerCase();
    if (!typed) return [];
    var used = {};
    var list = document.querySelector('[data-genre-list]');
    if (list) {
      list.querySelectorAll('input[name="genres[]"]').forEach(function (input) {
        used[(input.value || '').toLowerCase()] = true;
      });
    }
    var out = [];
    for (var i = 0; i < knownGenres.length; i++) {
      var name = knownGenres[i];
      if (typeof name !== 'string') continue;
      var low = name.toLowerCase();
      if (used[low] || low === typed || low.indexOf(typed) !== 0) continue;
      out.push(name);
    }
    out.sort(function (a, b) {
      if (a.length !== b.length) return a.length - b.length;
      var al = a.toLowerCase();
      var bl = b.toLowerCase();
      if (al < bl) return -1;
      if (al > bl) return 1;
      return 0;
    });
    return out.slice(0, 6);
  }

  function refreshGenreSuggest() {
    if (!genreNew || !genrePopup) return;
    var matches = genreMatches(genreNew.value);
    genrePopup.innerHTML = '';
    if (!matches.length) {
      hideGenreSuggest();
      return;
    }
    matches.forEach(function (name, index) {
      var option = document.createElement('button');
      option.type = 'button';
      option.className = 'genre-suggest-item';
      option.id = 'genre-suggest-' + index;
      option.setAttribute('role', 'option');
      option.setAttribute('data-genre-suggest', name);
      option.textContent = name;
      option.addEventListener('mousedown', function (event) {
        event.preventDefault();
        acceptGenreSuggest(name);
      });
      genrePopup.appendChild(option);
    });
    genrePopup.hidden = false;
    genreNew.setAttribute('aria-expanded', 'true');
    genreActive = 0;
    setGenreActive(0);
    openGenreSuggestPlace();
  }

  function acceptGenreSuggest(name) {
    if (!genreNew) return;
    genreNew.value = name;
    hideGenreSuggest();
    addGenreFromInput();
  }

  if (genreNew) {
    genrePopup = document.createElement('div');
    genrePopup.className = 'genre-suggest';
    genrePopup.id = 'genre-suggest';
    genrePopup.hidden = true;
    genrePopup.setAttribute('role', 'listbox');
    document.body.appendChild(genrePopup);
    genreNew.setAttribute('role', 'combobox');
    genreNew.setAttribute('aria-autocomplete', 'list');
    genreNew.setAttribute('aria-controls', 'genre-suggest');
    genreNew.setAttribute('aria-expanded', 'false');
    genreNew.addEventListener('focus', function () {
      genreFocusAt = Date.now();
    });
    genreNew.addEventListener('input', refreshGenreSuggest);
    genreNew.addEventListener('click', function () {
      if (genrePopup && !genrePopup.hidden) placeGenreSuggest();
    });
    genreNew.addEventListener('keydown', function (event) {
      var open = genrePopup && !genrePopup.hidden;
      if (event.key === 'ArrowDown') {
        if (!open) refreshGenreSuggest();
        if (genrePopup && !genrePopup.hidden) {
          event.preventDefault();
          if (open) setGenreActive(genreActive + 1);
        }
        return;
      }
      if (event.key === 'ArrowUp' && open) {
        event.preventDefault();
        setGenreActive(genreActive - 1);
        return;
      }
      if (event.key === 'Escape' && open) {
        event.preventDefault();
        hideGenreSuggest();
        return;
      }
      if (event.key !== 'Enter') return;
      event.preventDefault();
      if (open) {
        var current = genrePopup.querySelector('button.is-active');
        if (current) {
          acceptGenreSuggest(current.getAttribute('data-genre-suggest') || '');
          return;
        }
      }
      addGenreFromInput();
    });
    window.addEventListener('resize', placeGenreSuggest);
    window.addEventListener('scroll', placeGenreSuggest, true);
    if (window.visualViewport) {
      window.visualViewport.addEventListener('resize', placeGenreSuggest);
      window.visualViewport.addEventListener('scroll', placeGenreSuggest);
    }
    document.addEventListener('mousedown', function (event) {
      if (!genrePopup || genrePopup.hidden) return;
      if (genrePopup.contains(event.target) || genreNew.contains(event.target)) return;
      hideGenreSuggest();
    });
  }

  function addGenreFromInput() {
    var list = document.querySelector('[data-genre-list]');
    var field = document.querySelector('[data-genre-new]');
    if (!list || !field) return;
    var name = field.value.trim();
    if (name === '') return;
    var exists = false;
    list.querySelectorAll('input[name="genres[]"]').forEach(function (input) {
      if ((input.value || '').toLowerCase() === name.toLowerCase()) exists = true;
    });
    if (!exists) list.appendChild(genreRow(name));
    syncGenrePrimary();
    field.value = '';
    hideGenreSuggest();
    field.focus();
  }

  document.addEventListener('click', function (event) {
    if (event.target.closest('[data-add-genre]')) {
      event.preventDefault();
      addGenreFromInput();
      return;
    }
    var remove = event.target.closest('[data-remove-genre]');
    if (!remove) return;
    var row = remove.closest('[data-genre-row]');
    if (!row) return;
    var radio = row.querySelector('input[name="primary_genre"]');
    var wasPrimary = !!(radio && radio.checked);
    row.remove();
    if (wasPrimary) {
      var none = document.querySelector('[data-genre-primary-none]');
      if (none) none.checked = true;
    }
    syncGenrePrimary();
  });

  document.addEventListener('change', function (event) {
    if (event.target && event.target.name === 'primary_genre') syncGenrePrimary();
  });

  (function () {
    var list = document.querySelector('[data-genre-chips]');
    var menu = document.querySelector('[data-genre-menu]');
    var form = document.querySelector('[data-genre-primary-form]');
    var field = form ? form.querySelector('[data-genre-primary-value]') : null;
    var command = menu ? menu.querySelector('[data-genre-set-primary]') : null;
    if (!list || !menu || !form || !field || !command) return;

    var chip = null;
    var timer = 0;
    var moved = false;
    var pressX = 0;
    var pressY = 0;
    var suppressClick = false;

    function genreTarget(node) {
      var target = node && node.closest ? node.closest('[data-genre-chip]') : null;
      if (!target || !list.contains(target) || target.classList.contains('is-primary')) return null;
      if (!(target.getAttribute('data-genre-chip') || '')) return null;
      return target;
    }

    function closeMenu(restore) {
      if (menu.hidden) return;
      menu.hidden = true;
      var back = chip;
      chip = null;
      if (back) back.removeAttribute('aria-expanded');
      if (restore && back && back.focus) back.focus();
    }

    function openMenu(x, y, target, fromPointer) {
      if (chip && chip !== target) chip.removeAttribute('aria-expanded');
      chip = target;
      field.value = target.getAttribute('data-genre-chip') || '';
      target.setAttribute('aria-expanded', 'true');
      menu.hidden = false;
      var pad = 8;
      var w = menu.offsetWidth;
      var h = menu.offsetHeight;
      var left = Math.min(Math.max(pad, x), window.innerWidth - w - pad);
      var top = Math.min(Math.max(pad, y), window.innerHeight - h - pad);
      menu.style.left = left + 'px';
      menu.style.top = top + 'px';
      if (fromPointer) {
        suppressClick = true;
        window.setTimeout(function () { suppressClick = false; }, 700);
      }
      if (command.focus) command.focus();
    }

    function clearTimer() {
      if (!timer) return;
      window.clearTimeout(timer);
      timer = 0;
    }

    list.addEventListener('pointerdown', function (event) {
      var target = genreTarget(event.target);
      if (!target) return;
      if (event.button != null && event.button !== 0) return;
      moved = false;
      pressX = event.clientX;
      pressY = event.clientY;
      clearTimer();
      timer = window.setTimeout(function () {
        timer = 0;
        if (moved) return;
        openMenu(pressX, pressY, target, true);
      }, 500);
    });

    list.addEventListener('pointermove', function (event) {
      if (!timer) return;
      if (Math.abs(event.clientX - pressX) > 12 || Math.abs(event.clientY - pressY) > 12) {
        moved = true;
        clearTimer();
      }
    });

    list.addEventListener('pointerup', clearTimer);
    list.addEventListener('pointercancel', function () {
      moved = true;
      clearTimer();
    });

    list.addEventListener('contextmenu', function (event) {
      var target = genreTarget(event.target);
      if (!target) return;
      event.preventDefault();
      clearTimer();
      var fromTouch = event.pointerType === 'touch';
      openMenu(event.clientX, event.clientY, target, fromTouch);
    });

    list.addEventListener('keydown', function (event) {
      var target = genreTarget(event.target);
      if (!target) return;
      var menuKey = event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10');
      if (!menuKey) return;
      event.preventDefault();
      var rect = target.getBoundingClientRect();
      openMenu(rect.left, rect.bottom, target, false);
    });

    command.addEventListener('click', function (event) {
      event.preventDefault();
      if (!field.value || command.disabled) return;
      command.disabled = true;
      form.submit();
    });

    document.addEventListener('click', function (event) {
      if (!suppressClick || event.detail === 0) return;
      suppressClick = false;
      event.preventDefault();
      event.stopPropagation();
    }, true);

    document.addEventListener('click', function (event) {
      if (menu.hidden || menu.contains(event.target)) return;
      closeMenu(false);
    });

    document.addEventListener('keydown', function (event) {
      if (menu.hidden) return;
      if (event.key !== 'Escape' && event.keyCode !== 27) return;
      event.preventDefault();
      closeMenu(true);
    });
  })();

  var input = document.querySelector('[data-search-input]');
  if (input && !document.querySelector('[data-catalog]')) {
    var cards = document.querySelectorAll('[data-card]');
    var empty = document.querySelector('[data-search-empty]');

    bindTitleSearch(input, function () {
      var query = input.value.trim().toLowerCase();
      var visible = 0;
      for (var i = 0; i < cards.length; i++) {
        var hay = (cards[i].getAttribute('data-search') || '').toLowerCase();
        var show = !query || hay.indexOf(query) !== -1;
        cards[i].hidden = !show;
        if (show) visible += 1;
      }
      if (empty) empty.hidden = !(query && visible === 0);
    });
  }

  function folderRow(kind) {
    var specs = {
      video: { name: 'video_roots[]', cat: 'video_root_categories[]', smb: 'video_root_smb[]', smbPlaceholder: 'smb://nas/video', label: 'Video folder', placeholder: '/volume1/video' },
      music: { name: 'music_roots[]', cat: 'music_root_categories[]', smb: 'music_root_smb[]', smbPlaceholder: 'smb://nas/music', label: 'Music folder', placeholder: '/volume1/music' },
      'video-exclude': { name: 'video_excludes[]', label: 'Excluded video path', placeholder: '/volume1/video/skip-this' },
      'music-exclude': { name: 'music_excludes[]', label: 'Excluded music path', placeholder: '/volume1/music/skip-this' }
    };
    var spec = specs[kind] || specs.video;
    var row = document.createElement('div');
    row.className = 'folder-row';
    row.setAttribute('data-folder-row', '');

    var fields = document.createElement('div');
    fields.className = 'folder-fields';

    var label = document.createElement('label');
    label.className = 'visually-hidden';
    label.textContent = spec.label;

    var input = document.createElement('input');
    input.type = 'text';
    input.name = spec.name;
    input.className = 'folder-input';
    input.placeholder = spec.placeholder;
    input.spellcheck = false;
    input.setAttribute('autocapitalize', 'off');

    fields.appendChild(label);
    fields.appendChild(input);

    if (spec.cat) {
      var select = document.createElement('select');
      select.name = spec.cat;
      select.className = 'folder-input folder-category';
      select.setAttribute('data-source-category', kind);
      var existing = document.querySelector('[data-source-category="' + kind + '"]');
      select.innerHTML = existing ? existing.innerHTML : '<option value="">Uncategorized</option>';
      select.value = '';
      fields.appendChild(select);
    }

    if (spec.smb && document.querySelector('[data-kodi-smb]')) {
      fields.appendChild(kodiLabeled('SMB path', kodiText(spec.smb, spec.smbPlaceholder, '')));
    }

    var remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'btn btn-ghost';
    remove.setAttribute('data-remove-folder', '');
    remove.setAttribute('aria-label', 'Remove ' + spec.label.toLowerCase());
    remove.textContent = 'Remove';

    row.appendChild(fields);
    row.appendChild(remove);
    return row;
  }

  document.addEventListener('click', function (event) {
    var add = event.target.closest('[data-add-folder]');
    if (add) {
      event.preventDefault();
      var kind = add.getAttribute('data-add-folder');
      var list = document.querySelector('[data-folder-list="' + kind + '"]');
      if (!list) return;
      var row = folderRow(kind);
      list.appendChild(row);
      var field = row.querySelector('input');
      if (field) field.focus();
      return;
    }

    var remove = event.target.closest('[data-remove-folder]');
    if (!remove) return;
    var list = remove.closest('[data-folder-list]');
    var row = remove.closest('[data-folder-row]');
    if (!list || !row) return;
    event.preventDefault();
    var rows = list.querySelectorAll('[data-folder-row]');
    if (rows.length <= 1) {
      row.querySelectorAll('input[type="text"]').forEach(function (field) {
        field.value = '';
        field.classList.remove('is-source-present', 'is-source-absent');
      });
      var status = row.querySelector('.folder-status');
      if (status) status.remove();
      return;
    }
    row.remove();
  });

  function kodiText(name, placeholder, mode) {
    var input = document.createElement('input');
    input.type = mode === 'password' ? 'password' : 'text';
    input.name = name;
    input.className = 'folder-input';
    if (placeholder) input.placeholder = placeholder;
    input.spellcheck = false;
    input.setAttribute('autocapitalize', mode === 'words' ? 'words' : 'off');
    input.setAttribute('autocomplete', 'off');
    if (mode === 'numeric') input.setAttribute('inputmode', 'numeric');
    return input;
  }

  function kodiLabeled(labelText, input) {
    var label = document.createElement('label');
    label.className = 'kodi-field';
    var span = document.createElement('span');
    span.className = 'field-label';
    span.textContent = labelText;
    label.appendChild(span);
    label.appendChild(input);
    return label;
  }

  function kodiRow() {
    var row = document.createElement('div');
    row.className = 'folder-row';
    row.setAttribute('data-kodi-row', '');
    var fields = document.createElement('div');
    fields.className = 'folder-fields';
    var id = document.createElement('input');
    id.type = 'hidden';
    id.name = 'kodi_host_ids[]';
    fields.appendChild(id);
    fields.appendChild(kodiLabeled('Name', kodiText('kodi_host_names[]', 'Living room', 'words')));
    fields.appendChild(kodiLabeled('Host', kodiText('kodi_host_addresses[]', '192.168.1.20', '')));
    fields.appendChild(kodiLabeled('Port', kodiText('kodi_host_ports[]', '8080', 'numeric')));
    fields.appendChild(kodiLabeled('Username', kodiText('kodi_host_users[]', '', '')));
    fields.appendChild(kodiLabeled('Password', kodiText('kodi_host_passes[]', '', 'password')));
    var remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'btn btn-ghost';
    remove.setAttribute('data-remove-kodi', '');
    remove.setAttribute('aria-label', 'Remove Kodi host');
    remove.textContent = 'Remove';
    row.appendChild(fields);
    row.appendChild(remove);
    return row;
  }

  document.addEventListener('click', function (event) {
    var addKodi = event.target.closest('[data-add-kodi]');
    if (addKodi) {
      event.preventDefault();
      var list = document.querySelector('[data-kodi-list]');
      if (!list) return;
      var row = kodiRow();
      list.appendChild(row);
      var field = row.querySelector('input[type="text"]');
      if (field) field.focus();
      return;
    }
    var removeKodi = event.target.closest('[data-remove-kodi]');
    if (!removeKodi) return;
    var kodiList = removeKodi.closest('[data-kodi-list]');
    var kodiRowEl = removeKodi.closest('[data-kodi-row]');
    if (!kodiList || !kodiRowEl) return;
    event.preventDefault();
    var kodiRows = kodiList.querySelectorAll('[data-kodi-row]');
    if (kodiRows.length <= 1) {
      kodiRowEl.querySelectorAll('input').forEach(function (input) { input.value = ''; });
      return;
    }
    kodiRowEl.remove();
  });

  document.addEventListener('click', function (event) {
    var pick = event.target.closest('[data-kodi-host]');
    if (!pick) return;
    event.preventDefault();
    var id = pick.getAttribute('data-kodi-host') || '';
    if (id) {
      document.cookie = 'media_kodi_host=' + encodeURIComponent(id) + ';path=/;max-age=31536000;SameSite=Lax';
    }
    var menu = pick.closest('[data-menu]');
    if (!menu) return;
    var items = menu.querySelectorAll('[data-kodi-host]');
    for (var i = 0; i < items.length; i++) {
      var on = items[i] === pick;
      items[i].classList.toggle('is-selected', on);
      items[i].setAttribute('aria-checked', on ? 'true' : 'false');
    }
    var panel = menu.querySelector('[data-menu-panel]');
    var toggle = menu.querySelector('[data-menu-btn]');
    if (panel) panel.hidden = true;
    if (toggle) {
      toggle.setAttribute('aria-expanded', 'false');
      toggle.classList.remove('is-active');
    }
    var playName = (pick.textContent || '').replace(/^\s+|\s+$/g, '');
    if (playName) {
      var playLabel = 'Play on ' + playName;
      var plays = document.querySelectorAll('[data-kodi-play]');
      for (var p = 0; p < plays.length; p++) {
        if (!plays[p].hasAttribute('data-play-control')) plays[p].setAttribute('aria-label', playLabel);
        if (!plays[p].classList.contains('catalog-play-compact') && !plays[p].hasAttribute('data-play-control')) {
          plays[p].textContent = playLabel;
        }
      }
      var labeled = document.querySelectorAll('[data-kodi-label]');
      for (var q = 0; q < labeled.length; q++) labeled[q].setAttribute('data-kodi-label', playLabel);
      var engineLabels = document.querySelectorAll('[data-play-label-kodi]');
      for (var e = 0; e < engineLabels.length; e++) engineLabels[e].setAttribute('data-play-label-kodi', playLabel);
      var defaults = document.querySelectorAll('[data-play-control][data-play-default="kodi"]');
      for (var d = 0; d < defaults.length; d++) defaults[d].setAttribute('aria-label', playLabel);
    }
  });

  document.addEventListener('click', function (event) {
    var play = event.target.closest('[data-kodi-play]');
    if (!play || !window.fetch) return;
    if (play.hasAttribute('data-play-control') || play.hasAttribute('data-play-engine')) return;
    event.preventDefault();
    if (play.disabled) return;
    var url = play.getAttribute('data-kodi-url') || '';
    var id = play.getAttribute('data-kodi-id') || '';
    var scope = play.closest('[data-kodi-scope]') || play.closest('[data-quick-sheet]') || play.closest('.detail-stage');
    var status = scope ? scope.querySelector('[data-kodi-status]') : null;
    if (!status) status = document.querySelector('[data-catalog-kodi-status]');
    if (!status) status = document.querySelector('[data-kodi-status]');
    if (!url || !id) return;
    play.disabled = true;
    var statusScoped = '';
    if (status) {
      statusScoped = status.classList.contains('smart-hit-status') ? ' smart-hit-status' : '';
      status.hidden = false;
      status.className = 'form-banner' + statusScoped;
      status.setAttribute('role', 'status');
      status.textContent = 'Sending to Kodi…';
    }
    var body = new FormData();
    body.append('id', id);
    fetch(url, { method: 'POST', body: body, credentials: 'same-origin' })
      .then(function (res) { return res.json(); })
      .then(function (data) {
        if (!status) return;
        var ok = !!(data && data.ok);
        status.hidden = false;
        status.className = 'form-banner ' + (ok ? 'is-ok' : 'is-error') + statusScoped;
        status.setAttribute('role', ok ? 'status' : 'alert');
        status.textContent = ok
          ? ((data && data.message) || 'Playing.')
          : ((data && data.error) || 'Kodi did not start playback.');
        if (ok && window.mediaCatalogAfterPlay) window.mediaCatalogAfterPlay(id);
      })
      .catch(function () {
        if (!status) return;
        status.hidden = false;
        status.className = 'form-banner is-error' + statusScoped;
        status.setAttribute('role', 'alert');
        status.textContent = 'Could not reach Kodi.';
      })
      .then(function () {
        play.disabled = false;
      });
  });

  function playPreference() {
    return document.documentElement.getAttribute('data-play-pref') || 'auto';
  }

  function playIsIos() {
    return document.documentElement.getAttribute('data-ios') === '1';
  }

  function playEngineIds(node) {
    if (!node) return [];
    return (node.getAttribute('data-play-engines') || '').split(/\s+/);
  }

  function playEngineAllowed(node, id) {
    if (!id || !node) return false;
    if (playEngineIds(node).indexOf(id) === -1) return false;
    var client = node.getAttribute('data-play-client-' + id) || '';
    if (client === 'ios' && !playIsIos()) return false;
    return true;
  }

  function playChoose(pref, hasKodi, hasVlc) {
    if (pref === 'vlc') {
      if (hasVlc) return 'vlc';
      if (hasKodi) return 'kodi';
      return '';
    }
    if (pref === 'kodi') {
      if (hasKodi) return 'kodi';
      if (hasVlc) return 'vlc';
      return '';
    }
    if (hasKodi) return 'kodi';
    if (hasVlc) return 'vlc';
    return '';
  }

  function playSyncControl(node) {
    if (!node) return;
    var ids = playEngineIds(node);
    var hasKodi = ids.indexOf('kodi') !== -1;
    var hasVlc = ids.indexOf('vlc') !== -1 && playIsIos();
    var chosen = playChoose(playPreference(), hasKodi, hasVlc);
    if (!chosen && node.hasAttribute('data-play-needs-ios') && ids.indexOf('vlc') !== -1) chosen = 'vlc';
    if (chosen) node.setAttribute('data-play-default', chosen);
    if (node.hasAttribute('data-play-control')) {
      node.setAttribute('aria-label', chosen ? (node.getAttribute('data-play-label-' + chosen) || 'Play') : 'Play');
    }
  }

  function playSyncControls() {
    var nodes = document.querySelectorAll('[data-play-engines]');
    var i;
    for (i = 0; i < nodes.length; i++) playSyncControl(nodes[i]);
  }

  function playCopyEngines(from, to, id) {
    if (!from || !to) return;
    var engines = from.getAttribute('data-play-engines') || '';
    to.setAttribute('data-play-engines', engines);
    var ids = engines.split(/\s+/);
    var i;
    for (i = 0; i < ids.length; i++) {
      var eid = ids[i];
      if (!eid) continue;
      var client = from.getAttribute('data-play-client-' + eid);
      var label = from.getAttribute('data-play-label-' + eid);
      var url = from.getAttribute('data-play-url-' + eid);
      if (client) to.setAttribute('data-play-client-' + eid, client);
      if (label) to.setAttribute('data-play-label-' + eid, label);
      if (url) to.setAttribute('data-play-url-' + eid, url);
    }
    if (id) to.setAttribute('data-play-id', id);
    var preset = from.getAttribute('data-play-default') || '';
    if (preset) to.setAttribute('data-play-default', preset);
    playSyncControl(to);
  }

  var playMenu = null;
  var playMenuSource = null;
  var playSuppressClick = false;

  function playArmSuppress() {
    playSuppressClick = true;
    window.setTimeout(function () {
      playSuppressClick = false;
    }, 450);
  }

  function playCloseMenu() {
    if (!playMenu) return;
    playMenu.hidden = true;
    while (playMenu.firstChild) playMenu.removeChild(playMenu.firstChild);
    playMenuSource = null;
  }

  function playEnsureMenu() {
    if (playMenu) return playMenu;
    playMenu = document.createElement('div');
    playMenu.className = 'play-menu';
    playMenu.setAttribute('data-play-menu-panel', '');
    playMenu.setAttribute('role', 'menu');
    playMenu.setAttribute('aria-label', 'Play');
    playMenu.hidden = true;
    document.body.appendChild(playMenu);
    return playMenu;
  }

  function playHold(button) {
    button._playMenuHold = true;
    if (button._playMenuTimer) window.clearTimeout(button._playMenuTimer);
    button._playMenuTimer = window.setTimeout(function () {
      button._playMenuHold = false;
      button._playMenuTimer = 0;
    }, 700);
  }

  function playOpenMenu(button, x, y) {
    if (!button) return;
    var ids = playEngineIds(button);
    var items = [];
    var i;
    for (i = 0; i < ids.length; i++) {
      if (!playEngineAllowed(button, ids[i])) continue;
      items.push({
        id: ids[i],
        label: button.getAttribute('data-play-label-' + ids[i]) || ids[i]
      });
    }
    if (!items.length) return;
    var menu = playEnsureMenu();
    while (menu.firstChild) menu.removeChild(menu.firstChild);
    for (i = 0; i < items.length; i++) {
      var item = document.createElement('button');
      item.type = 'button';
      item.className = 'play-menu-item';
      item.setAttribute('role', 'menuitem');
      item.setAttribute('data-play-engine', items[i].id);
      item.textContent = items[i].label;
      menu.appendChild(item);
    }
    playMenuSource = button;
    menu.hidden = false;
    menu.style.left = '0px';
    menu.style.top = '0px';
    var width = menu.offsetWidth;
    var height = menu.offsetHeight;
    var left = typeof x === 'number' ? x : 8;
    var top = typeof y === 'number' ? y : 8;
    var maxLeft = window.innerWidth - width - 8;
    var maxTop = window.innerHeight - height - 8;
    if (left > maxLeft) left = maxLeft;
    if (top > maxTop) top = maxTop;
    if (left < 8) left = 8;
    if (top < 8) top = 8;
    menu.style.left = left + 'px';
    menu.style.top = top + 'px';
    playHold(button);
    playArmSuppress();
  }

  function playStatusFor(button) {
    var scope = null;
    if (button && button.closest) {
      scope = button.closest('[data-kodi-scope]') || button.closest('[data-quick-sheet]') || button.closest('.detail-stage') || button.closest('[data-play-scope]');
    }
    var status = scope ? scope.querySelector('[data-kodi-status]') : null;
    if (!status) status = document.querySelector('[data-catalog-kodi-status]');
    if (!status) status = document.querySelector('[data-kodi-status]');
    return status;
  }

  function playLaunch(engine, source) {
    if (!engine || !source || !window.fetch || source.disabled) return;
    var id = source.getAttribute('data-play-id') || source.getAttribute('data-kodi-id') || '';
    var url = source.getAttribute('data-play-url-' + engine) || '';
    if (engine === 'kodi' && !url) url = source.getAttribute('data-kodi-url') || '';
    var status = playStatusFor(source);
    var statusScoped = '';
    if (status && status.classList.contains('smart-hit-status')) statusScoped = ' smart-hit-status';
    function paint(kind, text) {
      if (!status) return;
      status.hidden = false;
      status.className = 'form-banner' + (kind ? ' ' + kind : '') + statusScoped;
      status.setAttribute('role', kind === 'is-error' ? 'alert' : 'status');
      status.textContent = text;
    }
    if (!url || !id) {
      paint('is-error', 'This item has no file to play.');
      return;
    }
    source.disabled = true;
    var pending = engine === 'kodi' ? 'Sending to Kodi\u2026' : (engine === 'vlc' ? 'Opening VLC\u2026' : 'Opening\u2026');
    var fail = engine === 'kodi' ? 'Kodi did not start playback.' : 'Playback did not start.';
    var unreachable = engine === 'kodi' ? 'Could not reach Kodi.' : 'Could not start playback.';
    paint('', pending);
    var body = new FormData();
    body.append('id', id);
    if (engine === 'vlc' && playIsIos()) body.append('ios', '1');
    fetch(url, { method: 'POST', body: body, credentials: 'same-origin' })
      .then(function (res) { return res.json(); })
      .then(function (data) {
        var ok = !!(data && data.ok);
        if (ok && data.url) {
          paint('is-ok', (data && data.message) || 'Opening VLC\u2026');
          if (window.mediaCatalogAfterPlay) window.mediaCatalogAfterPlay(id);
          document.documentElement.setAttribute('data-play-return', '1');
          window.location.href = data.url;
          return;
        }
        paint(ok ? 'is-ok' : 'is-error', ok ? ((data && data.message) || 'Playing.') : ((data && data.error) || fail));
        if (ok && window.mediaCatalogAfterPlay) window.mediaCatalogAfterPlay(id);
      })
      .catch(function () {
        paint('is-error', unreachable);
      })
      .then(function () {
        source.disabled = false;
      });
  }

  document.addEventListener('click', function (event) {
    var menuItem = event.target.closest('[data-play-menu-panel] [data-play-engine]');
    if (menuItem) {
      event.preventDefault();
      if (playSuppressClick) return;
      var menuEngine = menuItem.getAttribute('data-play-engine') || '';
      var menuSource = playMenuSource;
      playCloseMenu();
      if (menuSource) playLaunch(menuEngine, menuSource);
      return;
    }
    var direct = event.target.closest('[data-play-engine]');
    if (direct) {
      event.preventDefault();
      playCloseMenu();
      playLaunch(direct.getAttribute('data-play-engine') || '', direct);
      return;
    }
    var control = event.target.closest('[data-play-control]');
    if (control) {
      event.preventDefault();
      if (control._playMenuHold) {
        control._playMenuHold = false;
        return;
      }
      playCloseMenu();
      playLaunch(control.getAttribute('data-play-default') || '', control);
      return;
    }
    if (playMenu && !playMenu.hidden) playCloseMenu();
  });

  document.addEventListener('contextmenu', function (event) {
    var button = event.target.closest('[data-play-control]');
    if (!button) return;
    event.preventDefault();
    playOpenMenu(button, event.clientX, event.clientY);
  });

  document.addEventListener('pointerdown', function (event) {
    var button = event.target.closest('[data-play-control]');
    if (!button) return;
    if (event.button != null && event.button !== 0) return;
    button._playMenuHold = false;
    var x = event.clientX;
    var y = event.clientY;
    var moved = false;
    if (button._playPressTimer) window.clearTimeout(button._playPressTimer);
    button._playPressTimer = window.setTimeout(function () {
      button._playPressTimer = 0;
      if (moved) return;
      playOpenMenu(button, x, y);
    }, 500);
    function move(ev) {
      if (Math.abs(ev.clientX - x) > 12 || Math.abs(ev.clientY - y) > 12) {
        moved = true;
        if (button._playPressTimer) {
          window.clearTimeout(button._playPressTimer);
          button._playPressTimer = 0;
        }
      }
    }
    function end() {
      if (button._playPressTimer) {
        window.clearTimeout(button._playPressTimer);
        button._playPressTimer = 0;
      }
      button.removeEventListener('pointermove', move);
      button.removeEventListener('pointerup', end);
      button.removeEventListener('pointercancel', end);
    }
    button.addEventListener('pointermove', move);
    button.addEventListener('pointerup', end);
    button.addEventListener('pointercancel', end);
  });

  document.addEventListener('keydown', function (event) {
    if (!playMenu || playMenu.hidden) return;
    if (event.key !== 'Escape' && event.keyCode !== 27) return;
    event.preventDefault();
    playCloseMenu();
  });

  window.addEventListener('scroll', playCloseMenu, true);

  window.addEventListener('pageshow', function (event) {
    if (!event.persisted) return;
    if (document.documentElement.getAttribute('data-play-return') !== '1') return;
    window.location.reload();
  });

  document.addEventListener('click', function (event) {
    var addCat = event.target.closest('[data-add-category]');
    if (addCat) {
      event.preventDefault();
      var domain = addCat.getAttribute('data-add-category') || 'video';
      var list = document.querySelector('[data-category-list="' + domain + '"]');
      if (!list) return;
      var idName = domain === 'music' ? 'music_category_ids[]' : 'video_category_ids[]';
      var labelName = domain === 'music' ? 'music_category_labels[]' : 'video_category_labels[]';
      var row = document.createElement('div');
      row.className = 'folder-row';
      row.setAttribute('data-category-row', '');
      row.innerHTML = '<div class="folder-fields">' +
        '<input type="hidden" name="' + idName + '" value="">' +
        '<label class="visually-hidden">Category name</label>' +
        '<input type="text" name="' + labelName + '" class="folder-input" value="" placeholder="Category name" spellcheck="false">' +
        '</div>' +
        '<button type="button" class="btn btn-ghost" data-remove-category aria-label="Remove category">Remove</button>';
      list.appendChild(row);
      var field = row.querySelector('input[type="text"]');
      if (field) field.focus();
      return;
    }
    var removeCat = event.target.closest('[data-remove-category]');
    if (!removeCat) return;
    var list = removeCat.closest('[data-category-list]');
    var row = removeCat.closest('[data-category-row]');
    if (!list || !row) return;
    event.preventDefault();
    var rows = list.querySelectorAll('[data-category-row]');
    if (rows.length <= 1) {
      row.querySelectorAll('input').forEach(function (input) { input.value = ''; });
      return;
    }
    row.remove();
  });

  var configTabs = document.querySelectorAll('[data-config-tab]');
  if (configTabs.length) {
    function showConfigTab(id) {
      if (id !== 'video' && id !== 'music' && id !== 'general') {
        id = 'general';
      }
      configTabs.forEach(function (tab) {
        var on = tab.getAttribute('data-config-tab') === id;
        tab.classList.toggle('is-active', on);
        tab.setAttribute('aria-selected', on ? 'true' : 'false');
      });
      document.querySelectorAll('[data-config-panel]').forEach(function (panel) {
        panel.hidden = panel.getAttribute('data-config-panel') !== id;
      });
      var field = document.querySelector('[data-config-tab-field]');
      if (field) field.value = id;
      try {
        var url = new URL(window.location.href);
        url.searchParams.set('tab', id);
        history.replaceState(null, '', url.pathname + url.search + url.hash);
      } catch (err) {}
    }
    configTabs.forEach(function (tab) {
      tab.addEventListener('click', function () {
        showConfigTab(tab.getAttribute('data-config-tab') || 'general');
      });
    });
  }

  var catalog = document.querySelector('[data-catalog]');
  if (catalog) {
    var initialPosterSort = catalog.getAttribute('data-poster-sort') || 'title';
    var initialPosterDir = catalog.getAttribute('data-poster-dir') || 'asc';
    var initialGenreSort = catalog.getAttribute('data-genre-sort') || 'alpha';
    try { history.scrollRestoration = 'manual'; } catch (e) {}

    var catalogScrollTimer = 0;
    function catalogScrollKey(view) {
      view = view || catalog.getAttribute('data-view') || '';
      return 'media-catalog-scroll:' + location.pathname + ':' + view;
    }
    function catalogPersistScroll(view) {
      try {
        sessionStorage.setItem(catalogScrollKey(view), String(window.scrollY || window.pageYOffset || 0));
      } catch (e) {}
    }
    function catalogRestoreScroll() {
      var raw;
      try { raw = sessionStorage.getItem(catalogScrollKey()); } catch (e) { return; }
      if (raw == null || raw === '') return;
      var y = parseInt(raw, 10);
      if (!isFinite(y) || y < 1) return;
      function apply() {
        var max = Math.max(0, (document.documentElement.scrollHeight || 0) - window.innerHeight);
        var top = Math.min(y, max);
        if (Math.abs((window.scrollY || window.pageYOffset || 0) - top) > 1) window.scrollTo(0, top);
      }
      apply();
      requestAnimationFrame(apply);
      window.addEventListener('load', apply, { once: true });
      var n = 0;
      var timer = window.setInterval(function () {
        apply();
        n += 1;
        if (n >= 3) window.clearInterval(timer);
      }, 200);
    }

    // Groups render closed. Remember the open ones when a list row is opened,
    // including every parent of that row, and reopen them before scroll restore.
    function catalogOpenKey() {
      return 'media-catalog-open:' + location.pathname;
    }

    function catalogAncestorIds(row) {
      var ids = [];
      var seen = {};
      var current = row;
      var guard = 0;
      while (current && guard < 16) {
        guard += 1;
        var parentId = current.getAttribute('data-parent');
        if (!parentId || seen[parentId]) break;
        seen[parentId] = true;
        ids.unshift(parentId);
        current = null;
        for (var i = 0; i < groupRows.length; i += 1) {
          if (groupRows[i].getAttribute('data-group') === parentId) {
            current = groupRows[i];
            break;
          }
        }
      }
      return ids;
    }

    function catalogRememberOpen(row) {
      if (!row) return;
      var ids = [];
      var seen = {};
      function add(id) {
        if (!id || seen[id]) return;
        seen[id] = true;
        ids.push(id);
      }
      var ancestors = catalogAncestorIds(row);
      for (var a = 0; a < ancestors.length; a += 1) add(ancestors[a]);
      for (var g = 0; g < groupRows.length; g += 1) {
        var head = groupRows[g];
        var id = head.getAttribute('data-group');
        if (id && groupIsOpen(head)) add(id);
      }
      try {
        if (ids.length === 0) sessionStorage.removeItem(catalogOpenKey());
        else sessionStorage.setItem(catalogOpenKey(), JSON.stringify(ids));
      } catch (e) {}
    }

    function catalogRestoreOpen() {
      if (!catalog.querySelector('[data-list-body]')) return;
      var raw;
      try { raw = sessionStorage.getItem(catalogOpenKey()); } catch (e) { return; }
      if (raw == null || raw === '') return;
      try { sessionStorage.removeItem(catalogOpenKey()); } catch (e) {}
      var ids;
      try { ids = JSON.parse(raw); } catch (e) { return; }
      if (!ids || !ids.length) return;
      var want = {};
      var pending = [];
      var i;
      for (i = 0; i < ids.length; i += 1) {
        if (typeof ids[i] === 'string' && ids[i] !== '') pending.push(ids[i]);
      }
      for (i = 0; i < pending.length; i += 1) {
        var openId = pending[i];
        if (!openId || want[openId]) continue;
        want[openId] = true;
        var openHead = groupHeads[openId];
        if (!openHead) continue;
        var openParent = openHead.getAttribute('data-parent');
        if (openParent) pending.push(openParent);
      }
      eachGroupPreorder(function (row) {
        var gid = row.getAttribute('data-group');
        if (gid && want[gid]) setExpanded(gid, true);
      });
    }

    window.addEventListener('scroll', function () {
      if (catalogScrollTimer) return;
      catalogScrollTimer = window.setTimeout(function () {
        catalogScrollTimer = 0;
        catalogPersistScroll();
      }, 80);
    }, { passive: true });
    window.addEventListener('pagehide', function () { catalogPersistScroll(); });
    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'hidden') catalogPersistScroll();
    });
    document.addEventListener('click', function (event) {
      var link = event.target.closest('a[href]');
      if (!link) return;
      catalogPersistScroll();
      if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      if (link.getAttribute('target') === '_blank') return;
      var row = link.closest('tr');
      var body = catalog.querySelector('[data-list-body]');
      if (!row || !body || !body.contains(row)) return;
      catalogRememberOpen(row);
    }, true);
    window.addEventListener('pageshow', function (event) {
      if (!event.persisted) return;
      try { sessionStorage.removeItem(catalogOpenKey()); } catch (e) {}
    });

    function catalogSave() {
      var raw = JSON.stringify({
        view: catalog.getAttribute('data-view') || 'poster',
        columns: (catalog.getAttribute('data-cols') || 'title').trim().split(/\s+/),
        columns_known: Array.prototype.map.call(catalog.querySelectorAll('[data-col-id]'), function (box) {
          return box.getAttribute('data-col-id');
        }).filter(Boolean),
        sort: catalog.getAttribute('data-sort') || 'title',
        dir: catalog.getAttribute('data-dir') || 'asc',
        kinds: (catalog.getAttribute('data-kinds') || 'movie show documentary disc').trim().split(/\s+/),
        kinds_known: Array.prototype.map.call(catalog.querySelectorAll('[data-kind-filter]'), function (box) {
          return box.getAttribute('data-kind-filter');
        }).filter(Boolean),
        categories: (catalog.getAttribute('data-categories') || '').trim().split(/\s+/).filter(Boolean),
        categories_known: Array.prototype.map.call(catalog.querySelectorAll('[data-category-filter]'), function (box) {
          return box.getAttribute('data-category-filter');
        }).filter(Boolean),
        watched: (catalog.getAttribute('data-watched') || 'yes no').trim().split(/\s+/).filter(Boolean),
        watched_known: ['yes', 'no'],
        poster_sort: catalog.getAttribute('data-poster-sort') || 'title',
        poster_dir: catalog.getAttribute('data-poster-dir') || 'asc',
        genre_sort: catalog.getAttribute('data-genre-sort') === 'count' ? 'count' : 'alpha',
        browse: catalog.getAttribute('data-browse') === 'list' ? 'list' : 'poster',
        picture: catalog.getAttribute('data-picture') || 'all'
      });
      try { localStorage.setItem('media_catalog', raw); } catch (e) {}
      document.cookie = 'media_catalog=' + encodeURIComponent(raw) + ';path=/;max-age=31536000;SameSite=Lax';
    }

    function setView(view) {
      catalogPersistScroll(catalog.getAttribute('data-view-rendered') || catalog.getAttribute('data-view'));
      var genre = catalog.getAttribute('data-genre') || '';
      if (view === 'list' || view === 'poster') {
        catalog.setAttribute('data-browse', view);
        syncGenreLinks();
      }
      catalog.setAttribute('data-view', view);
      catalogSave();
      var rendered = catalog.getAttribute('data-view-rendered') || '';
      var path = window.location.pathname;
      if (view === 'genre') {
        if (genre !== '' || rendered !== 'genre') {
          window.location.href = path;
          return;
        }
        applySearch();
        return;
      }
      if (genre !== '') {
        if (view !== rendered) {
          window.location.href = path + '?genre=' + encodeURIComponent(genre) + '&view=' + encodeURIComponent(view);
          return;
        }
        applySearch();
        return;
      }
      if (view !== rendered) {
        window.location.reload();
        return;
      }
      applySearch();
    }

    function visibleCols() {
      return (catalog.getAttribute('data-cols') || '').trim().split(/\s+/).filter(Boolean);
    }

    function setCols(cols) {
      if (cols.indexOf('title') === -1) cols.unshift('title');
      catalog.setAttribute('data-cols', cols.join(' '));
      catalog.querySelectorAll('[data-col-id]').forEach(function (box) {
        box.checked = cols.indexOf(box.getAttribute('data-col-id')) !== -1;
      });
      catalogSave();
      listLayoutLocked = false;
      scheduleSections();
    }

    function sortValue(node, col) {
      return (node.getAttribute('data-sort-' + col) || node.getAttribute('data-sort-title') || '').toString();
    }

    function compareNodes(a, b, col, dir) {
      var av = sortValue(a, col);
      var bv = sortValue(b, col);
      if (col === 'personal' || col === 'format' || col === 'watched') {
        var aEmpty = av.charAt(0) === '0';
        var bEmpty = bv.charAt(0) === '0';
        if (aEmpty !== bEmpty) return aEmpty ? 1 : -1;
      }
      var cmp = av.localeCompare(bv, undefined, { numeric: true, sensitivity: 'base' });
      if (cmp === 0) cmp = sortValue(a, 'title').localeCompare(sortValue(b, 'title'), undefined, { numeric: true, sensitivity: 'base' });
      return cmp * dir;
    }

    function applySort() {
      var col = catalog.getAttribute('data-sort') || 'title';
      var dir = catalog.getAttribute('data-dir') === 'desc' ? -1 : 1;
      function bySort(a, b) {
        return compareNodes(a, b, col, dir);
      }
      var body = catalog.querySelector('[data-list-body]');
      if (body) {
        var roots = [];
        var map = {};
        Array.prototype.forEach.call(body.children, function (row) {
          var node = { head: row, kids: [] };
          var gid = row.getAttribute('data-group');
          if (gid) map[gid] = node;
          var parent = row.getAttribute('data-parent');
          if (!parent) {
            roots.push(node);
            return;
          }
          if (map[parent]) map[parent].kids.push(node);
          else roots.push(node);
        });
        function appendNode(node) {
          body.appendChild(node.head);
          node.kids.forEach(appendNode);
        }
        roots.sort(function (a, b) { return bySort(a.head, b.head); });
        roots.forEach(appendNode);
      }
      applyPosterSort();
      scheduleSections();
    }

    function applyPosterSort() {
      var grid = catalog.querySelector('[data-poster-grid]');
      if (!grid) return;
      var col = catalog.getAttribute('data-poster-sort') || 'title';
      var dir = catalog.getAttribute('data-poster-dir') === 'desc' ? -1 : 1;
      var cards = Array.prototype.slice.call(grid.querySelectorAll('[data-card]'));
      cards.sort(function (a, b) {
        return compareNodes(a, b, col, dir);
      });
      rebuildPosterBuckets(grid, cards);
    }

    function posterBucketLabel(card, col) {
      return (card.getAttribute('data-bucket-' + col) || '').trim() || '—';
    }

    function rebuildPosterBuckets(grid, cards) {
      if (!grid) return;
      grid.querySelectorAll('[data-poster-bucket]').forEach(function (el) {
        el.remove();
      });
      var col = catalog.getAttribute('data-poster-sort') || 'title';
      var last = null;
      cards.forEach(function (card) {
        grid.appendChild(card);
        var label = posterBucketLabel(card, col);
        if (label !== last) {
          var head = document.createElement('h2');
          head.className = 'poster-bucket';
          head.setAttribute('data-poster-bucket', '');
          head.textContent = label;
          grid.insertBefore(head, card);
          last = label;
        }
      });
      syncPosterBuckets();
    }

    function syncPosterBuckets() {
      var grid = catalog.querySelector('[data-poster-grid]');
      if (!grid) return;
      var heading = null;
      var any = false;
      Array.prototype.forEach.call(grid.children, function (el) {
        if (el.hasAttribute('data-poster-bucket')) {
          if (heading) heading.hidden = !any;
          heading = el;
          any = false;
          return;
        }
        if (el.hasAttribute('data-card') && !el.hidden) any = true;
      });
      if (heading) heading.hidden = !any;
    }

    // Rows are indexed once. A search used to scan every child row for each group.
    var childRows = {};
    var groupRows = [];
    var expandBtns = {};
    var topCards = [];
    var stashTemplates = {};
    var groupHeads = {};
    var allowKey = null;
    var kindSet = null;
    var catSet = null;
    var watchSet = null;
    var noKids = [];

    function indexNode(el) {
      var groupId = el.getAttribute('data-group');
      if (groupId) {
        groupRows.push(el);
        groupHeads[groupId] = el;
      }
      var parentId = el.getAttribute('data-parent');
      if (parentId) {
        if (!childRows[parentId]) childRows[parentId] = [];
        childRows[parentId].push(el);
      }
      var expandId = el.getAttribute('data-expand');
      if (expandId && !expandBtns[expandId]) expandBtns[expandId] = el;
      if (el.hasAttribute('data-card') && !parentId) topCards.push(el);
      if (el.hasAttribute('data-search')) {
        el._searchHay = (el.getAttribute('data-search') || '').toLowerCase();
      }
    }

    function indexCatalog() {
      childRows = {};
      groupRows = [];
      expandBtns = {};
      topCards = [];
      stashTemplates = {};
      groupHeads = {};
      var nodes = catalog.querySelectorAll('[data-group], [data-parent], [data-card], [data-expand]');
      var i;
      for (i = 0; i < nodes.length; i += 1) {
        if (nodes[i].closest && nodes[i].closest('template')) continue;
        indexNode(nodes[i]);
      }
      var stashes = catalog.querySelectorAll('template[data-stash]');
      for (i = 0; i < stashes.length; i += 1) {
        var stashId = stashes[i].getAttribute('data-stash') || '';
        if (stashId) stashTemplates[stashId] = stashes[i];
        if (!stashes[i].content) continue;
        var inner = stashes[i].content.querySelectorAll('[data-group], [data-parent], [data-card], [data-expand]');
        var n;
        for (n = 0; n < inner.length; n += 1) indexNode(inner[n]);
      }
    }

    function kidsOf(id) {
      return childRows[id] || noKids;
    }

    function searchHay(el) {
      if (el._searchHay == null) {
        el._searchHay = (el.getAttribute('data-search') || '').toLowerCase();
      }
      return el._searchHay;
    }

    function allowSet(raw) {
      var parts = (raw || '').trim().split(/\s+/);
      var set = null;
      for (var i = 0; i < parts.length; i += 1) {
        if (!parts[i]) continue;
        if (!set) set = {};
        set[parts[i]] = true;
      }
      return set;
    }

    function ensureAllow() {
      var key = (catalog.getAttribute('data-kinds') || '') + '\n' + (catalog.getAttribute('data-categories') || '') + '\n' + (catalog.getAttribute('data-watched') || '');
      if (key === allowKey) return;
      allowKey = key;
      kindSet = allowSet(catalog.getAttribute('data-kinds'));
      catSet = allowSet(catalog.getAttribute('data-categories'));
      watchSet = allowSet(catalog.getAttribute('data-watched'));
    }

    function setRowHidden(row, hidden) {
      if (row.hidden !== hidden) row.hidden = hidden;
    }

    function kindAllowed(el) {
      if (!kindSet) return true;
      return !!kindSet[el.getAttribute('data-kind') || 'movie'];
    }

    function categoryAllowed(el) {
      if (!catSet) return true;
      return !!catSet[el.getAttribute('data-category') || 'none'];
    }

    // Folder, season, and episode headers omit data-watched. A mix of watched
    // and unwatched children stays visible so each file can still be filtered.
    function watchStateOf(el) {
      if (el._watchState) return el._watchState;
      var marked = el.getAttribute('data-watched');
      var state = 'no';
      if (marked === 'yes' || marked === 'no' || marked === 'mixed') {
        state = marked;
      } else {
        var id = el.getAttribute('data-group');
        var kids = id ? kidsOf(id) : noKids;
        if (kids.length) {
          var anyYes = false;
          var anyNo = false;
          var i;
          var st;
          for (i = 0; i < kids.length; i += 1) {
            st = watchStateOf(kids[i]);
            if (st === 'yes' || st === 'mixed') anyYes = true;
            if (st === 'no' || st === 'mixed') anyNo = true;
          }
          if (anyYes && anyNo) state = 'mixed';
          else if (anyYes) state = 'yes';
        }
      }
      el._watchState = state;
      return state;
    }

    function watchAllowed(el) {
      if (!watchSet || (watchSet.yes && watchSet.no)) return true;
      var state = watchStateOf(el);
      if (state === 'mixed') return !!(watchSet.yes || watchSet.no);
      if (state === 'yes') return !!watchSet.yes;
      return !!watchSet.no;
    }

    function discsSelected() {
      return (' ' + (catalog.getAttribute('data-kinds') || '') + ' ').indexOf(' disc ') !== -1;
    }

    function pictureAllowed(el) {
      if (!discsSelected()) return true;
      var mode = catalog.getAttribute('data-picture') || 'all';
      if (!mode || mode === 'all') return true;
      var raw = el.getAttribute('data-picture');
      if (raw == null || raw === '') raw = 'flat';
      var parts = raw.replace(/^\s+|\s+$/g, '').split(/\s+/);
      var i;
      for (i = 0; i < parts.length; i += 1) {
        if (parts[i] === mode) return true;
      }
      return false;
    }

    function rowAllowed(el) {
      ensureAllow();
      if (el.hasAttribute('data-continue') && el.getAttribute('data-watched') !== 'yes') return false;
      return kindAllowed(el) && categoryAllowed(el) && watchAllowed(el) && pictureAllowed(el);
    }

    function tokenHit(raw, set) {
      if (!set) return true;
      var parts = (raw || '').trim().split(/\s+/);
      var i;
      for (i = 0; i < parts.length; i += 1) {
        if (parts[i] && set[parts[i]]) return true;
      }
      return false;
    }

    function genreCardAllowed(card) {
      ensureAllow();
      return tokenHit(card.getAttribute('data-kinds'), kindSet) && tokenHit(card.getAttribute('data-categories'), catSet) && pictureAllowed(card);
    }

    function searchQuery() {
      return searchCommitted;
    }

    function searchHit(el, query) {
      return !query || searchHay(el).indexOf(query) !== -1;
    }

    function groupIsOpen(head) {
      var id = head.getAttribute('data-group');
      var btn = id ? expandBtns[id] : null;
      if (!btn) btn = head.querySelector('[data-expand]');
      return !!(btn && btn.getAttribute('aria-expanded') === 'true');
    }

    function stashBody(id) {
      var template = stashTemplates[id];
      if (!template || !template.content) return null;
      return template.content.querySelector('tbody');
    }

    function kidsParked(id) {
      var kids = kidsOf(id);
      if (!kids.length) return true;
      var tbody = stashBody(id);
      return !!(tbody && kids[0].parentNode === tbody);
    }

    function attachKids(id) {
      var head = groupHeads[id];
      var body = catalog.querySelector('[data-list-body]');
      if (!head || !body || head.parentNode !== body) return;
      var kids = kidsOf(id);
      var after = head;
      var i;
      for (i = 0; i < kids.length; i += 1) {
        var row = kids[i];
        if (row.parentNode !== body || row.previousSibling !== after) {
          body.insertBefore(row, after.nextSibling);
        }
        after = row;
      }
    }

    function detachKids(id) {
      var tbody = stashBody(id);
      if (!tbody) return;
      var kids = kidsOf(id);
      var i;
      for (i = 0; i < kids.length; i += 1) {
        var row = kids[i];
        var nested = row.getAttribute('data-group');
        if (nested) detachKids(nested);
        if (row.parentNode !== tbody) tbody.appendChild(row);
      }
    }

    function setExpanded(id, open) {
      var btn = expandBtns[id];
      var kids = kidsOf(id);
      var i;
      var row;
      var nested;
      if (!open) {
        if ((!btn || btn.getAttribute('aria-expanded') !== 'true') && kidsParked(id)) return;
        if (btn && btn.getAttribute('aria-expanded') !== 'false') btn.setAttribute('aria-expanded', 'false');
        for (i = 0; i < kids.length; i += 1) {
          row = kids[i];
          nested = row.getAttribute('data-group');
          if (nested) setExpanded(nested, false);
          setRowHidden(row, true);
        }
        detachKids(id);
        scheduleSections();
        return;
      }
      if (btn && btn.getAttribute('aria-expanded') !== 'true') btn.setAttribute('aria-expanded', 'true');
      attachKids(id);
      var query = searchQuery();
      for (i = 0; i < kids.length; i += 1) {
        row = kids[i];
        setRowHidden(row, !(searchHit(row, query) && rowAllowed(row)));
      }
      scheduleSections();
    }

    function eachGroupPreorder(fn) {
      var byParent = {};
      var roots = [];
      var i;
      var head;
      var parentId;
      for (i = 0; i < groupRows.length; i += 1) {
        head = groupRows[i];
        parentId = head.getAttribute('data-parent');
        if (parentId) {
          if (!byParent[parentId]) byParent[parentId] = [];
          byParent[parentId].push(head);
        } else {
          roots.push(head);
        }
      }
      function walk(node) {
        fn(node);
        var gid = node.getAttribute('data-group');
        var nested = gid ? byParent[gid] : null;
        if (!nested) return;
        var k;
        for (k = 0; k < nested.length; k += 1) walk(nested[k]);
      }
      for (i = 0; i < roots.length; i += 1) walk(roots[i]);
    }

    var searchCommitted = '';

    function applySearch() {
      var query = searchQuery();
      var visible = 0;
      var view = catalog.getAttribute('data-view') || 'poster';
      ensureAllow();

      eachGroupPreorder(function (head) {
        var id = head.getAttribute('data-group');
        if (!id) return;
        var kids = kidsOf(id);
        var headHit = !query || searchHit(head, query);
        var kidHit = false;
        if (query) {
          for (var k = 0; k < kids.length; k += 1) {
            if (searchHit(kids[k], query)) {
              kidHit = true;
              break;
            }
          }
        }
        var show = rowAllowed(head) && (headHit || kidHit);
        var nested = head.hasAttribute('data-parent');
        if (!nested) {
          setRowHidden(head, !show);
        } else if (!show) {
          setRowHidden(head, true);
        }
        if (!show) {
          setExpanded(id, false);
        } else if (query && kidHit) {
          setExpanded(id, true);
        } else {
          setExpanded(id, groupIsOpen(head));
        }
      });

      for (var c = 0; c < topCards.length; c += 1) {
        var card = topCards[c];
        setRowHidden(card, !rowAllowed(card) || !!(query && searchHay(card).indexOf(query) === -1));
      }

      var layout = catalog.querySelector('[data-layout="' + view + '"]');
      if (view === 'genre') {
        var genreCards = catalog.querySelectorAll('[data-genre-card]');
        for (var gi = 0; gi < genreCards.length; gi += 1) {
          var gcard = genreCards[gi];
          var gshow = genreCardAllowed(gcard) && searchHit(gcard, query);
          setRowHidden(gcard, !gshow);
          if (gshow) visible += 1;
        }
      } else if (layout) {
        if (view === 'list') {
          layout.querySelectorAll('[data-group], tr[data-card]:not([data-parent])').forEach(function (row) {
            if (!row.hidden) visible += 1;
          });
        } else {
          layout.querySelectorAll('[data-card]').forEach(function (card) {
            if (!card.hidden) visible += 1;
          });
        }
      }
      syncPosterBuckets();
      syncContinueRail();
      var continueCards = catalog.querySelectorAll('[data-continue]');
      var ci;
      for (ci = 0; ci < continueCards.length; ci += 1) {
        if (!continueCards[ci].hidden) visible += 1;
      }
      scheduleSections();
      var empty = document.querySelector('[data-search-empty]');
      if (empty) {
        var watchParts = (catalog.getAttribute('data-watched') || 'yes no').trim().split(/\s+/);
        var watchNarrowed = watchParts.indexOf('yes') === -1 || watchParts.indexOf('no') === -1;
        var pictureMode = catalog.getAttribute('data-picture') || 'all';
        var pictureNarrowed = discsSelected() && pictureMode !== '' && pictureMode !== 'all';
        var showEmpty = visible === 0 && (query || (catalog.getAttribute('data-kinds') || '') === '' || watchNarrowed || pictureNarrowed || (view === 'genre' && catalog.querySelector('[data-genre-card]')));
        empty.hidden = !showEmpty;
        if (showEmpty) empty.textContent = query ? 'No titles match that search.' : 'No titles match that filter.';
      }
    }

    function syncContinueRail() {
      var rail = catalog.querySelector('[data-continue-rail]');
      if (!rail) return;
      var cards = rail.querySelectorAll('[data-continue]');
      var any = false;
      var i;
      for (i = 0; i < cards.length; i += 1) {
        if (!cards[i].hidden) any = true;
      }
      rail.hidden = !any;
    }

    catalog.querySelectorAll('[data-catalog-view]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        setView(btn.getAttribute('data-catalog-view') || 'poster');
      });
    });

    function syncSortOptions() {
      var col = catalog.getAttribute('data-sort') || 'title';
      catalog.querySelectorAll('[data-sort-panel] [data-sort]').forEach(function (btn) {
        var on = btn.getAttribute('data-sort') === col;
        btn.classList.toggle('is-active', on);
        btn.setAttribute('aria-checked', on ? 'true' : 'false');
      });
    }

    catalog.querySelectorAll('[data-sort]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var col = btn.getAttribute('data-sort');
        if (!col) return;
        var current = catalog.getAttribute('data-sort');
        var dir = catalog.getAttribute('data-dir') || 'asc';
        if (current === col) dir = dir === 'asc' ? 'desc' : 'asc';
        else dir = 'asc';
        catalog.setAttribute('data-sort', col);
        catalog.setAttribute('data-dir', dir);
        syncSortOptions();
        applySort();
        catalogSave();
      });
    });

    function syncPosterSort() {
      var col = catalog.getAttribute('data-poster-sort') || 'title';
      var dir = catalog.getAttribute('data-poster-dir') || 'asc';
      catalog.querySelectorAll('[data-poster-choice]').forEach(function (btn) {
        var on = btn.getAttribute('data-poster-choice') === col && (btn.getAttribute('data-poster-dir') || 'asc') === dir;
        btn.classList.toggle('is-active', on);
        btn.setAttribute('aria-checked', on ? 'true' : 'false');
      });
    }

    catalog.querySelectorAll('[data-poster-choice]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var col = btn.getAttribute('data-poster-choice') || 'title';
        var dir = btn.getAttribute('data-poster-dir') === 'desc' ? 'desc' : 'asc';
        catalog.setAttribute('data-poster-sort', col);
        catalog.setAttribute('data-poster-dir', dir);
        syncPosterSort();
        applyPosterSort();
        catalogSave();
        applySearch();
        closeSortPanel();
      });
    });

    function syncGenreSort() {
      var mode = catalog.getAttribute('data-genre-sort') === 'count' ? 'count' : 'alpha';
      catalog.querySelectorAll('[data-genre-sort]').forEach(function (btn) {
        var on = btn.getAttribute('data-genre-sort') === mode;
        btn.classList.toggle('is-active', on);
        btn.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
    }

    function sortGenreIndex() {
      var grid = catalog.querySelector('[data-genre-index]');
      if (!grid) return;
      var mode = catalog.getAttribute('data-genre-sort') === 'count' ? 'count' : 'alpha';
      var cards = Array.prototype.slice.call(grid.querySelectorAll('[data-genre-card]'));
      cards.sort(function (a, b) {
        var an = a.getAttribute('data-genre-name') || '';
        var bn = b.getAttribute('data-genre-name') || '';
        var aLast = an.toLowerCase() === 'uncategorized';
        var bLast = bn.toLowerCase() === 'uncategorized';
        if (aLast !== bLast) return aLast ? 1 : -1;
        if (mode === 'count') {
          var ac = parseInt(a.getAttribute('data-count') || '0', 10) || 0;
          var bc = parseInt(b.getAttribute('data-count') || '0', 10) || 0;
          if (ac !== bc) return bc - ac;
        }
        return an.localeCompare(bn, undefined, { numeric: true, sensitivity: 'base' });
      });
      cards.forEach(function (card) { grid.appendChild(card); });
    }

    function syncPictureFilter() {
      var mode = catalog.getAttribute('data-picture') || 'all';
      catalog.querySelectorAll('[data-picture-filter]').forEach(function (btn) {
        var on = btn.getAttribute('data-picture-filter') === mode;
        btn.classList.toggle('is-active', on);
        btn.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
    }

    catalog.querySelectorAll('[data-picture-filter]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var mode = btn.getAttribute('data-picture-filter') || 'all';
        var allowed = { all: true, '3d': true, flat: true, '4k': true, uhd: true, '1080p': true, bluray: true, dvd: true };
        if (!allowed[mode]) mode = 'all';
        catalog.setAttribute('data-picture', mode);
        syncPictureFilter();
        catalogSave();
        applySearch();
      });
    });

    catalog.querySelectorAll('[data-genre-sort]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var mode = btn.getAttribute('data-genre-sort') === 'count' ? 'count' : 'alpha';
        catalog.setAttribute('data-genre-sort', mode);
        syncGenreSort();
        sortGenreIndex();
        catalogSave();
        applySearch();
      });
    });

    function syncGenreLinks() {
      var browse = catalog.getAttribute('data-browse') === 'list' ? 'list' : 'poster';
      catalog.querySelectorAll('[data-genre-card]').forEach(function (card) {
        var base = card.getAttribute('data-genre-base') || '';
        var name = card.getAttribute('data-genre-name') || '';
        if (!base) return;
        card.setAttribute('href', base + '?genre=' + encodeURIComponent(name) + '&view=' + encodeURIComponent(browse));
      });
    }

    function syncWatchMode() {
      var raw = (catalog.getAttribute('data-watched') || 'yes no').trim();
      var mode = 'all';
      if (raw === 'yes') mode = 'yes';
      else if (raw === 'no') mode = 'no';
      catalog.querySelectorAll('[data-watch-mode]').forEach(function (btn) {
        var on = btn.getAttribute('data-watch-mode') === mode;
        btn.classList.toggle('is-active', on);
        btn.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
    }

    catalog.querySelectorAll('[data-watch-mode]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var mode = btn.getAttribute('data-watch-mode') || 'all';
        var value = mode === 'yes' ? 'yes' : (mode === 'no' ? 'no' : 'yes no');
        catalog.setAttribute('data-watched', value);
        syncWatchMode();
        catalogSave();
        applySearch();
      });
    });

    var colPanel = catalog.querySelector('[data-col-panel]');
    var listHead = catalog.querySelector('[data-list-head]');
    var colPressTimer = 0;
    var colOpenedByPress = false;

    function closeColPanel() {
      if (!colPanel || colPanel.hidden) return;
      colPanel.hidden = true;
    }

    function openColPanel(clientX, clientY) {
      if (!colPanel) return;
      colPanel.hidden = false;
      var pad = 8;
      var w = colPanel.offsetWidth;
      var h = colPanel.offsetHeight;
      var x = Math.min(Math.max(pad, clientX), window.innerWidth - w - pad);
      var y = Math.min(Math.max(pad, clientY), window.innerHeight - h - pad);
      colPanel.style.left = x + 'px';
      colPanel.style.top = y + 'px';
    }

    var sortPanel = catalog.querySelector('[data-sort-panel]');
    var sortOpen = catalog.querySelector('[data-sort-open]');

    function closeSortPanel() {
      if (!sortPanel || sortPanel.hidden) return;
      sortPanel.hidden = true;
      if (sortOpen) sortOpen.setAttribute('aria-expanded', 'false');
    }

    function openSortPanel(anchor) {
      if (!sortPanel) return;
      sortPanel.hidden = false;
      if (sortOpen) sortOpen.setAttribute('aria-expanded', 'true');
      var pad = 8;
      var w = sortPanel.offsetWidth;
      var h = sortPanel.offsetHeight;
      var x = pad;
      var y = pad;
      if (anchor && anchor.getBoundingClientRect) {
        var rect = anchor.getBoundingClientRect();
        x = rect.left;
        y = rect.bottom + 6;
      }
      x = Math.min(Math.max(pad, x), window.innerWidth - w - pad);
      y = Math.min(Math.max(pad, y), window.innerHeight - h - pad);
      sortPanel.style.left = x + 'px';
      sortPanel.style.top = y + 'px';
    }

    if (sortOpen && sortPanel) {
      sortOpen.addEventListener('click', function (event) {
        event.preventDefault();
        event.stopPropagation();
        if (sortPanel.hidden) openSortPanel(sortOpen);
        else closeSortPanel();
      });
      document.addEventListener('click', function (event) {
        if (sortPanel.hidden) return;
        if (sortPanel.contains(event.target) || sortOpen.contains(event.target)) return;
        closeSortPanel();
      });
    }

    var catalogToolbarSync = function () {};
    var catalogToolbar = catalog.querySelector('.catalog-toolbar');
    var catalogHeader = document.querySelector('.site-header');
    if (catalogToolbar && catalogHeader) {
      var barHide = 0;
      var barLastY = window.scrollY || window.pageYOffset || 0;
      var barMode = 'down';
      var barAnchor = barLastY;
      var barHideAtTurn = 0;
      var barArmed = false;
      var barDownSinceUp = 0;
      var barTick = false;
      var barHome = 0;
      var barWidth = window.innerWidth || 0;
      var barWriting = false;
      var barPending = false;
      var barDocked = false;
      var barStick = '';
      var barOverlay = false;
      var barAriaHidden = false;
      var barHeaderPx = 0;
      var barFull = 0;
      if (barLastY < 0) barLastY = 0;

      function barReadHome() {
        var docked = catalogToolbar.classList.contains('is-scroll-dock');
        // offsetTop while sticky is not the resting position. Drop the class
        // only for the read, and ignore the scroll events that reflow fires.
        barWriting = true;
        if (docked) catalogToolbar.classList.remove('is-scroll-dock');
        barHome = catalogToolbar.offsetTop;
        if (docked) catalogToolbar.classList.add('is-scroll-dock');
        barWriting = false;
      }

      function barScrolledInto(y, headerBottom) {
        return y - (barHome - headerBottom);
      }

      // Header and toolbar sizes are read here, not while scrolling. A layout
      // read on each scroll event makes the page hitch.
      // Picture-format chips appear when Discs is checked, after the first
      // measure. The hide distance has to follow that height or the new row
      // stays on screen after the rest of the bar has slid away.
      function barNoteHeight(next) {
        if (next < 1) return;
        if (Math.abs(next - barFull) < 1) return;
        var prev = barFull;
        var wasHidden = prev > 0 && barHide >= prev - 0.5;
        barFull = next;
        if (wasHidden) {
          barHide = barFull;
          barHideAtTurn = barHide;
        } else if (barHide > barFull) {
          barHide = barFull;
          if (barHideAtTurn > barFull) barHideAtTurn = barFull;
        } else {
          return;
        }
        var yNow = window.scrollY || window.pageYOffset || 0;
        if (yNow < 0) yNow = 0;
        barPaint(yNow);
      }

      function barMeasure() {
        var bottom = catalogHeader.getBoundingClientRect().bottom;
        if (bottom > 0) barHeaderPx = bottom;
        barNoteHeight(catalogToolbar.offsetHeight);
      }

      function barPaint(y) {
        var headerBottom = barHeaderPx;
        var full = barFull;
        if (full < 1) return;
        if (barHide < 0) barHide = 0;
        if (barHide > full) barHide = full;
        var into = barScrolledInto(y, headerBottom);
        var shown = full - barHide;
        var stick = (headerBottom - barHide) + 'px';
        var overlay = shown > 0.5 && into > full;
        var hidden = barHide >= full - 0.5;
        // Wake-from-sleep fires a burst of scroll and resize events. Writing
        // the same sticky top again makes Firefox scroll-anchor, which fires
        // another scroll. Skip unchanged writes so that burst can end.
        barWriting = true;
        if (!barDocked) {
          catalogToolbar.classList.add('is-scroll-dock');
          barDocked = true;
        }
        if (stick !== barStick) {
          catalogToolbar.style.setProperty('--catalog-toolbar-stick', stick);
          barStick = stick;
        }
        if (overlay !== barOverlay) {
          catalogToolbar.classList.toggle('is-overlay', overlay);
          barOverlay = overlay;
        }
        if (hidden !== barAriaHidden) {
          if (hidden) catalogToolbar.setAttribute('aria-hidden', 'true');
          else catalogToolbar.removeAttribute('aria-hidden');
          barAriaHidden = hidden;
        }
        barWriting = false;
        if (!barPending) return;
        barPending = false;
        barSchedule();
      }

      function barUpdate() {
        var y = window.scrollY || window.pageYOffset || 0;
        if (y < 0) y = 0;
        var delta = y - barLastY;
        if (delta === 0) return;
        barLastY = y;
        var headerBottom = barHeaderPx;
        var full = barFull;
        var into = barScrolledInto(y, headerBottom);
        var offset = window.innerHeight || 0;

        if (full < 1 || y <= 0 || into <= 0) {
          barHide = 0;
          barArmed = false;
          barMode = 'down';
          barAnchor = y;
          barHideAtTurn = 0;
          barDownSinceUp = 0;
          barPaint(y);
          return;
        }

        if (delta > 0) {
          if (barMode === 'up') {
            barDownSinceUp += delta;
            if (barDownSinceUp < 24) {
              barPaint(y);
              return;
            }
            delta = barDownSinceUp;
            barDownSinceUp = 0;
          }
          barMode = 'down';
          barHide = Math.min(full, barHide + delta);
          barAnchor = y;
          barHideAtTurn = barHide;
          if (barHide >= full - 0.5 && into >= full - 0.5) barArmed = true;
          closeSortPanel();
        } else if (delta < 0) {
          barDownSinceUp = 0;
          if (barMode !== 'up') {
            barMode = 'up';
            barAnchor = y - delta;
            barHideAtTurn = barHide;
          }
          if (!barArmed || into < full) {
            barHide = Math.max(0, barHide + delta);
            if (barHide >= full - 0.5 && into >= full - 0.5) barArmed = true;
            else barArmed = false;
          } else {
            var climbed = barAnchor - y;
            if (climbed > offset) {
              barHide = Math.max(0, barHideAtTurn - (climbed - offset));
              if (barHide <= 0) barArmed = false;
            } else {
              barHide = barHideAtTurn;
            }
          }
        }
        barPaint(y);
      }

      function barSchedule() {
        if (barTick || barWriting) return;
        barTick = true;
        window.requestAnimationFrame(function () {
          barTick = false;
          if (barWriting || document.hidden) return;
          barUpdate();
        });
      }

      catalogToolbarSync = function () {
        if (barWriting) return;
        barNoteHeight(catalogToolbar.offsetHeight);
      };
      barReadHome();
      barMeasure();
      barPaint(barLastY);
      if (typeof ResizeObserver === 'function') {
        var barObserver = new ResizeObserver(function () {
          if (barWriting || document.hidden) return;
          catalogToolbarSync();
        });
        barObserver.observe(catalogToolbar);
      }
      window.addEventListener('scroll', function () {
        if (barWriting) {
          barPending = true;
          return;
        }
        barSchedule();
      }, { passive: true });
      window.addEventListener('resize', function () {
        var w = window.innerWidth || 0;
        // A scrollbar appearing is a few pixels. Measuring on that resize
        // toggles sticky and can queue another resize forever.
        if (Math.abs(w - barWidth) < 24) return;
        barWidth = w;
        if (barTick || barWriting) return;
        barTick = true;
        window.requestAnimationFrame(function () {
          barTick = false;
          barReadHome();
          barMeasure();
          var yNow = window.scrollY || window.pageYOffset || 0;
          if (yNow < 0) yNow = 0;
          barLastY = yNow;
          if (barFull > 0 && barHide > barFull) barHide = barFull;
          barPaint(yNow);
        });
      });
    }

    if (colPanel && listHead) {
      var clearingHeaderSelection = false;

      function clearHeaderSelection() {
        if (clearingHeaderSelection || !window.getSelection) return;
        var sel = window.getSelection();
        if (!sel || !sel.anchorNode) return;
        var node = sel.anchorNode;
        var el = node.nodeType === 1 ? node : node.parentNode;
        if (!el || !listHead.contains(el)) return;
        clearingHeaderSelection = true;
        try {
          if (sel.removeAllRanges) sel.removeAllRanges();
          else if (sel.empty) sel.empty();
        } finally {
          clearingHeaderSelection = false;
        }
      }

      listHead.addEventListener('selectstart', function (event) {
        event.preventDefault();
      });
      document.addEventListener('selectionchange', clearHeaderSelection);
      listHead.addEventListener('contextmenu', function (event) {
        event.preventDefault();
        clearHeaderSelection();
        openColPanel(event.clientX, event.clientY);
      });
      listHead.addEventListener('touchstart', function (event) {
        if (!event.touches || !event.touches[0]) return;
        var touch = event.touches[0];
        colOpenedByPress = false;
        clearHeaderSelection();
        colPressTimer = window.setTimeout(function () {
          colOpenedByPress = true;
          clearHeaderSelection();
          openColPanel(touch.clientX, touch.clientY);
        }, 520);
      }, { passive: true });
      listHead.addEventListener('touchend', function (event) {
        window.clearTimeout(colPressTimer);
        clearHeaderSelection();
        if (colOpenedByPress) {
          event.preventDefault();
        }
      });
      listHead.addEventListener('touchmove', function () {
        window.clearTimeout(colPressTimer);
      }, { passive: true });
      listHead.addEventListener('touchcancel', function () {
        window.clearTimeout(colPressTimer);
        clearHeaderSelection();
      });
      listHead.addEventListener('click', function (event) {
        if (!colOpenedByPress) return;
        event.preventDefault();
        event.stopPropagation();
        colOpenedByPress = false;
      }, true);
      document.addEventListener('click', function (event) {
        if (colPanel.hidden) return;
        if (colPanel.contains(event.target)) return;
        closeColPanel();
      });
    }

    catalog.addEventListener('click', function (event) {
      var exp = event.target.closest('[data-expand]');
      if (exp) {
        event.preventDefault();
        var gid = exp.getAttribute('data-expand');
        setExpanded(gid, exp.getAttribute('aria-expanded') !== 'true');
        return;
      }
      var openList = event.target.closest('[data-open-list]');
      if (openList) {
        event.preventDefault();
        var sid = openList.getAttribute('data-open-list');
        setView('list');
        setExpanded(sid, true);
        var head = catalog.querySelector('[data-group="' + sid + '"]');
        if (head && head.scrollIntoView) head.scrollIntoView({ block: 'center' });
      }
    });

    catalog.querySelectorAll('[data-kind-filter]').forEach(function (box) {
      box.addEventListener('change', function () {
        var kinds = [];
        catalog.querySelectorAll('[data-kind-filter]').forEach(function (item) {
          if (item.checked) kinds.push(item.getAttribute('data-kind-filter'));
        });
        if (kinds.length === 0) {
          box.checked = true;
          kinds = [box.getAttribute('data-kind-filter')];
        }
        catalog.setAttribute('data-kinds', kinds.join(' '));
        catalogToolbarSync();
        catalogSave();
        applySearch();
      });
    });

    catalog.querySelectorAll('[data-category-filter]').forEach(function (box) {
      box.addEventListener('change', function () {
        var cats = [];
        catalog.querySelectorAll('[data-category-filter]').forEach(function (item) {
          if (item.checked) cats.push(item.getAttribute('data-category-filter'));
        });
        if (cats.length === 0) {
          box.checked = true;
          cats = [box.getAttribute('data-category-filter')];
        }
        catalog.setAttribute('data-categories', cats.join(' '));
        catalogSave();
        applySearch();
      });
    });

    catalog.querySelectorAll('[data-watched-filter]').forEach(function (box) {
      box.addEventListener('change', function () {
        var flags = [];
        catalog.querySelectorAll('[data-watched-filter]').forEach(function (item) {
          if (item.checked) flags.push(item.getAttribute('data-watched-filter'));
        });
        if (flags.length === 0) {
          box.checked = true;
          flags = [box.getAttribute('data-watched-filter')];
        }
        catalog.setAttribute('data-watched', flags.join(' '));
        syncWatchMode();
        catalogSave();
        applySearch();
      });
    });

    catalog.querySelectorAll('[data-col-id]').forEach(function (box) {
      box.addEventListener('change', function () {
        if (box.disabled) {
          box.checked = true;
          return;
        }
        var cols = visibleCols().filter(function (id) { return id !== box.getAttribute('data-col-id'); });
        if (box.checked) cols.push(box.getAttribute('data-col-id'));
        setCols(cols);
      });
    });

    var search = document.querySelector('[data-search-input]');
    if (search) {
      bindTitleSearch(search, function () {
        searchCommitted = search.value.trim().toLowerCase();
        applySearch();
      });
    }

    var listBody = catalog.querySelector('[data-list-body]');
    if (listBody) {
      listBody.addEventListener('click', function (event) {
        if (event.target.closest('a, [data-expand], [data-poster-open]')) return;
        var row = event.target.closest('tr[data-card]');
        if (!row) return;
        var link = row.querySelector('a.catalog-row-link');
        if (!link) return;
        catalogRememberOpen(row);
        catalogPersistScroll();
        window.location.href = link.href;
      });
    }

    var sectionStarts = [];
    var sectionCursor = -1;
    var sectionHold = false;
    var sectionRefresh = 0;
    var listLayoutLocked = false;
    var listLayoutWidth = 0;
    var quickLast = null;

    function sectionHeaderOffset() {
      var header = document.querySelector('.site-header');
      var height = header ? header.offsetHeight : 0;
      if (height < 48) height = 176;
      return height + 8;
    }

    function placeSectionNav() {
      var prev = catalog.querySelector('[data-section-dir="prev"]');
      var header = document.querySelector('.site-header');
      if (!prev || !header) return;
      var bottom = header.getBoundingClientRect().bottom;
      if (bottom < 48) bottom = header.offsetHeight || 176;
      prev.style.top = Math.round(bottom + 8) + 'px';
    }

    function docTop(el) {
      return el.getBoundingClientRect().top + (window.scrollY || window.pageYOffset || 0);
    }

    function sectionKey(title) {
      var text = (title || '').replace(/^\s+/, '');
      var i;
      var ch;
      for (i = 0; i < text.length; i += 1) {
        ch = text.charAt(i);
        if (ch >= '0' && ch <= '9') return ch;
        if (ch.toUpperCase() !== ch.toLowerCase()) return ch.toUpperCase();
      }
      return '#';
    }

    function visibleSectionNodes() {
      var view = catalog.getAttribute('data-view') || '';
      var out = [];
      var nodes;
      var i;
      if (view === 'genre') return out;
      if (view === 'poster') {
        nodes = catalog.querySelectorAll('[data-poster-grid] [data-card]');
      } else if (view === 'list') {
        var body = catalog.querySelector('[data-list-body]');
        nodes = body ? body.children : [];
      } else {
        return out;
      }
      for (i = 0; i < nodes.length; i += 1) {
        var el = nodes[i];
        if (!el || el.nodeType !== 1) continue;
        if (el.hidden) continue;
        if (view === 'list' && el.hasAttribute('data-parent')) continue;
        if (view === 'list' && !el.hasAttribute('data-group') && !el.hasAttribute('data-card')) continue;
        out.push(el);
      }
      return out;
    }

    function letterSectionStarts() {
      var nodes = visibleSectionNodes();
      var header = sectionHeaderOffset();
      var starts = [];
      var last = null;
      var i;
      for (i = 0; i < nodes.length; i += 1) {
        var el = nodes[i];
        var key = sectionKey(el.getAttribute('data-sort-title') || '');
        if (key === last) continue;
        last = key;
        var target = el;
        var prev = el.previousElementSibling;
        if (prev && prev.hasAttribute('data-poster-bucket') && !prev.hidden) target = prev;
        starts.push(Math.max(0, docTop(target) - header));
      }
      return starts;
    }

    function genreSectionStarts() {
      var grid = catalog.querySelector('[data-genre-index]');
      if (!grid) return [];
      var nodes = grid.querySelectorAll('[data-genre-card]');
      var cards = [];
      var i;
      for (i = 0; i < nodes.length; i += 1) {
        if (!nodes[i].hidden) cards.push(nodes[i]);
      }
      if (!cards.length) return [];
      var sample = cards[0].getBoundingClientRect();
      if (sample.height < 1 || sample.width < 1) return [];
      var styles = window.getComputedStyle(grid);
      var gap = parseFloat(styles.rowGap || styles.gap || '0');
      if (!isFinite(gap)) gap = 0;
      var rowH = sample.height + gap;
      var cols = Math.max(1, Math.round((grid.clientWidth + gap) / (sample.width + gap)));
      var page = Math.max(rowH, Math.round((window.innerHeight || 640) * 0.88));
      var step = Math.max(cols, Math.floor(page / rowH) * cols);
      var origin = sample.top + (window.scrollY || window.pageYOffset || 0);
      var header = sectionHeaderOffset();
      var starts = [];
      var n;
      for (n = 0; n < cards.length; n += step) {
        var row = Math.floor(n / cols);
        starts.push(Math.max(0, origin + (row * rowH) - header));
      }
      return starts;
    }

    function lockListColumns() {
      var table = catalog.querySelector('.catalog-table');
      if (!table) return false;
      var wrap = table.parentNode;
      var ths = table.querySelectorAll('thead th');
      if (!ths.length || !wrap) return false;
      var i;
      for (i = 0; i < ths.length; i += 1) ths[i].style.width = '';
      // Measure while columns size to their content. A fixed layout keeps a
      // column that was hidden at width 0, so showing it again still reads 0.
      table.style.tableLayout = 'auto';
      table.style.width = '100%';
      table.style.maxWidth = '100%';
      table.style.minWidth = '0';
      void table.offsetWidth;
      var limit = wrap.clientWidth ? Math.floor(wrap.clientWidth) : 0;
      if (limit < 1) return false;

      function plainText(cell) {
        var text = cell.textContent || '';
        text = text.replace(/, primary genre/g, '');
        text = text.replace(/\s+/g, ' ');
        return text.replace(/^\s+|\s+$/g, '');
      }

      function textBox(text, sample) {
        if (!text || !sample) return 0;
        var cs = window.getComputedStyle(sample);
        var span = document.createElement('span');
        span.style.cssText = 'position:fixed;left:-10000px;top:0;visibility:hidden;white-space:nowrap;width:auto;max-width:none;';
        span.style.font = cs.font;
        span.style.letterSpacing = cs.letterSpacing;
        span.style.textTransform = cs.textTransform;
        span.textContent = text;
        document.body.appendChild(span);
        var width = span.getBoundingClientRect().width;
        var pad = (parseFloat(cs.paddingLeft) || 0) + (parseFloat(cs.paddingRight) || 0);
        span.remove();
        if (!(width > 0)) return 0;
        return Math.ceil(width + pad) + 2;
      }

      var rows = table.tBodies[0] ? table.tBodies[0].rows : [];
      var kindsOn = ' ' + (catalog.getAttribute('data-kinds') || '') + ' ';
      var longest = {};
      var samples = {};
      var r;
      var c;
      for (r = 0; r < rows.length; r += 1) {
        if (rows[r].hidden || rows[r].hasAttribute('data-parent')) continue;
        var kind = rows[r].getAttribute('data-kind') || '';
        if (kind && kindsOn.indexOf(' ' + kind + ' ') < 0) continue;
        var cells = rows[r].cells;
        for (c = 0; c < cells.length; c += 1) {
          var id = cells[c].getAttribute('data-col') || '';
          if (!id || id === 'title' || id === 'poster') continue;
          var text = plainText(cells[c]);
          if (!samples[id]) samples[id] = cells[c];
          if (text.length > (longest[id] ? longest[id].length : 0)) longest[id] = text;
        }
      }

      var widths = [];
      var titleAt = -1;
      var posterAt = -1;
      for (i = 0; i < ths.length; i += 1) {
        var col = ths[i].getAttribute('data-col') || '';
        if (ths[i].offsetWidth < 1) {
          widths.push(0);
          continue;
        }
        if (col === 'title') {
          titleAt = i;
          widths.push(0);
          continue;
        }
        if (col === 'poster') {
          posterAt = i;
          widths.push(Math.ceil(ths[i].getBoundingClientRect().width));
          continue;
        }
        var headW = textBox(plainText(ths[i]), ths[i]);
        if (ths[i].querySelector('.sort-btn')) headW += 14;
        var bodyW = textBox(longest[col] || '', samples[col] || null);
        var colW = headW > bodyW ? headW : bodyW;
        if (col === 'year') {
          var rootPx = parseFloat(window.getComputedStyle(document.documentElement).fontSize) || 16;
          var yearCap = Math.round(4.75 * rootPx);
          if (yearCap > 0 && colW > yearCap) colW = yearCap;
        }
        widths.push(colW);
      }

      var locked = posterAt >= 0 ? widths[posterAt] : 0;
      if (locked > limit) locked = limit;
      if (posterAt >= 0) widths[posterAt] = locked;
      var flex = 0;
      for (i = 0; i < widths.length; i += 1) {
        if (i === titleAt || i === posterAt || widths[i] <= 0) continue;
        flex += widths[i];
      }
      var titleMin = titleAt >= 0 ? Math.round(limit * 0.42) : 0;
      if (titleMin > limit - locked) titleMin = Math.max(0, limit - locked);
      var room = limit - locked - titleMin;
      if (room < 0) room = 0;
      if (flex > room && flex > 0) {
        var scale = room / flex;
        flex = 0;
        for (i = 0; i < widths.length; i += 1) {
          if (i === titleAt || i === posterAt || widths[i] <= 0) continue;
          widths[i] = widths[i] * scale;
          flex += widths[i];
        }
      }
      if (titleAt >= 0) widths[titleAt] = Math.max(limit * 0.4, limit - locked - flex);

      var total = 0;
      var last = -1;
      for (i = 0; i < widths.length; i += 1) {
        if (widths[i] > 0) {
          total += widths[i];
          last = i;
        }
      }
      if (total < 1 || last < 0) return true;
      table.style.tableLayout = 'fixed';
      var slackAt = titleAt >= 0 ? titleAt : last;
      var used = 0;
      for (i = 0; i < ths.length; i += 1) {
        if (widths[i] <= 0) {
          ths[i].style.width = '0';
          continue;
        }
        if (i === slackAt) continue;
        var pct = Math.floor(widths[i] / total * 1000) / 10;
        used += pct;
        ths[i].style.width = pct + '%';
      }
      ths[slackAt].style.width = (Math.round((100 - used) * 10) / 10) + '%';
      listLayoutWidth = window.innerWidth || listLayoutWidth;
      return true;
    }

    function refreshSections() {
      if (!listLayoutLocked && lockListColumns()) listLayoutLocked = true;
      var view = catalog.getAttribute('data-view') || '';
      sectionStarts = view === 'genre' ? genreSectionStarts() : letterSectionStarts();
      if (!sectionHold) sectionCursor = -1;
      placeSectionNav();
      paintSectionNav();
    }

    function scheduleSections() {
      if (sectionRefresh) return;
      sectionRefresh = window.requestAnimationFrame(function () {
        sectionRefresh = 0;
        refreshSections();
      });
    }

    function currentSectionIndex() {
      if (sectionCursor >= 0) return sectionCursor;
      var y = window.scrollY || window.pageYOffset || 0;
      var idx = 0;
      var i;
      for (i = 0; i < sectionStarts.length; i += 1) {
        if (sectionStarts[i] <= y + 12) idx = i;
      }
      return idx;
    }

    function paintSectionNav() {
      var prev = catalog.querySelector('[data-section-dir="prev"]');
      var next = catalog.querySelector('[data-section-dir="next"]');
      if (!prev || !next) return;
      var idx = currentSectionIndex();
      var single = sectionStarts.length < 2;
      var atStart = single || idx <= 0;
      var atEnd = single || idx >= sectionStarts.length - 1;
      prev.classList.toggle('is-dim', atStart);
      next.classList.toggle('is-dim', atEnd);
      prev.setAttribute('aria-disabled', atStart ? 'true' : 'false');
      next.setAttribute('aria-disabled', atEnd ? 'true' : 'false');
    }

    function stepSection(dir) {
      if (!sectionStarts.length) return;
      var idx = currentSectionIndex();
      var next = idx + dir;
      if (next < 0) next = 0;
      if (next >= sectionStarts.length) next = sectionStarts.length - 1;
      if (next === idx) {
        sectionCursor = idx;
        paintSectionNav();
        return;
      }
      sectionCursor = next;
      var top = sectionStarts[next];
      if (top < 0) top = 0;
      try {
        window.scrollTo({ top: top, behavior: 'smooth' });
      } catch (err) {
        window.scrollTo(0, top);
      }
      paintSectionNav();
    }

    function bindSectionNav() {
      var buttons = catalog.querySelectorAll('[data-section-dir]');
      var repeat = 0;
      var delay = 0;
      function stopHold() {
        if (delay) { window.clearTimeout(delay); delay = 0; }
        if (repeat) { window.clearInterval(repeat); repeat = 0; }
        sectionHold = false;
        sectionCursor = -1;
        paintSectionNav();
        window.removeEventListener('pointerup', stopHold);
        window.removeEventListener('pointercancel', stopHold);
      }
      Array.prototype.forEach.call(buttons, function (btn) {
        var dir = btn.getAttribute('data-section-dir') === 'prev' ? -1 : 1;
        btn.addEventListener('pointerdown', function (event) {
          if (event.button != null && event.button !== 0) return;
          if (btn.classList.contains('is-dim')) return;
          event.preventDefault();
          sectionHold = true;
          stepSection(dir);
          try { btn.setPointerCapture(event.pointerId); } catch (err) {}
          delay = window.setTimeout(function () {
            delay = 0;
            repeat = window.setInterval(function () { stepSection(dir); }, 500);
          }, 500);
          window.addEventListener('pointerup', stopHold);
          window.addEventListener('pointercancel', stopHold);
        });
        btn.addEventListener('click', function (event) {
          event.preventDefault();
        });
      });
      var sectionScrollTick = 0;
      window.addEventListener('scroll', function () {
        if (sectionHold || sectionScrollTick) return;
        sectionScrollTick = window.requestAnimationFrame(function () {
          sectionScrollTick = 0;
          paintSectionNav();
        });
      }, { passive: true });
      var sectionResize = 0;
      window.addEventListener('resize', function () {
        if (sectionResize) return;
        sectionResize = window.requestAnimationFrame(function () {
          sectionResize = 0;
          var width = window.innerWidth || 0;
          if (listLayoutWidth && Math.abs(width - listLayoutWidth) >= 80) listLayoutLocked = false;
          refreshSections();
        });
      });
    }

    function quickBits(card) {
      var bits = [];
      var year = card.getAttribute('data-quick-year') || '';
      if (!year || year === '—' || year === 'Year unknown') bits.push('Year unknown');
      else bits.push(year);
      var rating = card.getAttribute('data-quick-rating') || '';
      if (rating) bits.push(rating);
      var seasons = parseInt(card.getAttribute('data-quick-seasons') || '0', 10) || 0;
      var episodes = parseInt(card.getAttribute('data-quick-episodes') || '0', 10) || 0;
      var parts = parseInt(card.getAttribute('data-quick-parts') || '0', 10) || 0;
      if (parts > 0) bits.push(parts === 1 ? '1 part' : (parts + ' parts'));
      else if (seasons > 0) {
        bits.push(seasons === 1 ? '1 season' : (seasons + ' seasons'));
        if (episodes > 0) bits.push(episodes === 1 ? '1 episode' : (episodes + ' episodes'));
      } else if (episodes > 0) {
        bits.push(episodes === 1 ? '1 episode' : (episodes + ' episodes'));
      }
      return bits.join(' · ');
    }

    function syncQuickWatch(card) {
      var sheet = catalog.querySelector('[data-quick-sheet]');
      var watch = sheet ? sheet.querySelector('[data-quick-watch]') : null;
      if (!watch || !card || quickLast !== card) return;
      watch.textContent = card.getAttribute('data-watched') === 'yes' ? 'Mark unwatched' : 'Mark watched';
    }

    function clearContinueFor(idsRaw) {
      var ids = (idsRaw || '').split(/\s+/);
      var cards = catalog.querySelectorAll('[data-continue]');
      var i;
      var c;
      var parts;
      var p;
      for (i = 0; i < cards.length; i += 1) {
        c = cards[i];
        parts = (c.getAttribute('data-watch-ids') || '').split(/\s+/);
        for (p = 0; p < parts.length; p += 1) {
          if (parts[p] && ids.indexOf(parts[p]) !== -1) {
            c.setAttribute('data-watched', 'no');
            c._watchState = 'no';
            break;
          }
        }
      }
    }

    function applyWatchState(card, state) {
      var next = state === 'yes' ? 'yes' : 'no';
      card.setAttribute('data-watched', next);
      card._watchState = next;
      if (next === 'no') clearContinueFor(card.getAttribute('data-watch-ids') || '');
      allowKey = null;
      applySearch();
      syncQuickWatch(card);
    }

    function toggleWatched(card) {
      if (!card || card._watchBusy) return;
      var ids = (card.getAttribute('data-watch-ids') || '').replace(/^\s+|\s+$/g, '');
      var url = catalog.getAttribute('data-watch-url') || '';
      if (!ids || !url || !window.fetch) return;
      var next = card.getAttribute('data-watched') === 'yes' ? 'no' : 'yes';
      card._watchBusy = true;
      var body = new FormData();
      body.append('ids', ids);
      body.append('state', next);
      body.append('label', card.getAttribute('data-quick-title') || '');
      fetch(url, { method: 'POST', body: body, credentials: 'same-origin' })
        .then(function (res) { return res.json(); })
        .then(function (data) {
          if (!data || !data.ok) return;
          applyWatchState(card, (data.state === 'yes' || data.state === 'no') ? data.state : next);
        })
        .catch(function () {})
        .then(function () { card._watchBusy = false; });
    }

    function openQuick(card) {
      var sheet = catalog.querySelector('[data-quick-sheet]');
      if (!sheet) return;
      quickLast = card;
      var title = sheet.querySelector('[data-quick-title]');
      var meta = sheet.querySelector('[data-quick-meta]');
      var blurb = sheet.querySelector('[data-quick-blurb]');
      var details = sheet.querySelector('[data-quick-details]');
      var play = sheet.querySelector('[data-play-control]');
      var status = sheet.querySelector('[data-kodi-status]');
      if (title) title.textContent = card.getAttribute('data-quick-title') || '';
      if (meta) meta.textContent = quickBits(card);
      if (blurb) {
        var text = card.getAttribute('data-quick-blurb') || '';
        blurb.textContent = text;
        blurb.hidden = text === '';
      }
      if (details) details.setAttribute('href', card.getAttribute('data-quick-href') || card.getAttribute('href') || '#');
      if (play) {
        var playId = card.getAttribute('data-quick-play') || '';
        play.setAttribute('data-play-id', playId);
        if (play.hasAttribute('data-kodi-id')) play.setAttribute('data-kodi-id', playId);
        playSyncControl(play);
        var allowed = false;
        var engines = playEngineIds(play);
        var ei;
        for (ei = 0; ei < engines.length; ei++) {
          if (playEngineAllowed(play, engines[ei])) allowed = true;
        }
        play.hidden = !(playId && allowed);
      }
      if (status) {
        status.hidden = true;
        status.textContent = '';
      }
      syncQuickWatch(card);
      sheet.hidden = false;
      var focusTarget = (play && !play.hidden) ? play : details;
      if (focusTarget && focusTarget.focus) focusTarget.focus();
    }

    function closeQuick() {
      var sheet = catalog.querySelector('[data-quick-sheet]');
      if (!sheet || sheet.hidden) return;
      sheet.hidden = true;
      var back = quickLast;
      quickLast = null;
      if (back && back.focus) back.focus();
    }

    window.mediaCatalogAfterPlay = function (id) {
      if (!id) return;
      var nodes = catalog.querySelectorAll('[data-quick]');
      var i;
      for (i = 0; i < nodes.length; i += 1) {
        var ids = (nodes[i].getAttribute('data-watch-ids') || '').split(/\s+/);
        if (ids.indexOf(id) !== -1) applyWatchState(nodes[i], 'yes');
      }
    };

    catalog.addEventListener('pointerdown', function (event) {
      var card = event.target.closest('[data-quick]');
      if (!card || !catalog.contains(card)) return;
      var pressed = event.target.closest('button, a');
      if (pressed && pressed !== card) return;
      if (event.button != null && event.button !== 0) return;
      card._holdFired = false;
      card._holdMoved = false;
      var x = event.clientX;
      var y = event.clientY;
      if (card._holdTimer) window.clearTimeout(card._holdTimer);
      card._holdTimer = window.setTimeout(function () {
        card._holdTimer = 0;
        if (card._holdMoved || card._holdFired) return;
        card._holdFired = true;
        toggleWatched(card);
      }, 500);
      function move(ev) {
        if (Math.abs(ev.clientX - x) > 12 || Math.abs(ev.clientY - y) > 12) {
          card._holdMoved = true;
          if (card._holdTimer) {
            window.clearTimeout(card._holdTimer);
            card._holdTimer = 0;
          }
        }
      }
      function end() {
        if (card._holdTimer) {
          window.clearTimeout(card._holdTimer);
          card._holdTimer = 0;
        }
        card.removeEventListener('pointermove', move);
        card.removeEventListener('pointerup', end);
        card.removeEventListener('pointercancel', end);
      }
      card.addEventListener('pointermove', move);
      card.addEventListener('pointerup', end);
      card.addEventListener('pointercancel', end);
    });

    catalog.addEventListener('contextmenu', function (event) {
      var card = event.target.closest('[data-quick]');
      if (!card || !catalog.contains(card)) return;
      var pressed = event.target.closest('button, a');
      if (pressed && pressed !== card) return;
      event.preventDefault();
      if (card._holdTimer) {
        window.clearTimeout(card._holdTimer);
        card._holdTimer = 0;
      }
      if (card._holdFired) return;
      card._holdFired = true;
      toggleWatched(card);
      window.setTimeout(function () { card._holdFired = false; }, 400);
    });

    catalog.addEventListener('click', function (event) {
      if (event.target.closest('[data-quick-close]')) {
        event.preventDefault();
        closeQuick();
        return;
      }
      var mark = event.target.closest('[data-quick-watch]');
      if (mark) {
        event.preventDefault();
        if (quickLast) toggleWatched(quickLast);
        return;
      }
      var card = event.target.closest('[data-quick]');
      if (!card || !catalog.contains(card)) return;
      if (event.target.closest('[data-kodi-play], [data-play-control]')) return;
      var innerLink = event.target.closest('a');
      if (innerLink && innerLink !== card) return;
      if (card._holdFired || card._holdMoved) {
        event.preventDefault();
        card._holdFired = false;
        card._holdMoved = false;
        return;
      }
      if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      event.preventDefault();
      openQuick(card);
    });

    document.addEventListener('keydown', function (event) {
      if (event.key !== 'Escape' && event.keyCode !== 27) return;
      var sheet = catalog.querySelector('[data-quick-sheet]');
      if (!sheet || sheet.hidden) return;
      event.preventDefault();
      closeQuick();
    });

    try {
      var stored = localStorage.getItem('media_catalog');
      if (stored) {
        var parsed = JSON.parse(stored);
        if (parsed && typeof parsed === 'object') {
          var genreFocusNow = catalog.getAttribute('data-genre') || '';
          if (!genreFocusNow && parsed.view) catalog.setAttribute('data-view', parsed.view);
          if (parsed.sort) catalog.setAttribute('data-sort', parsed.sort);
          if (parsed.dir) catalog.setAttribute('data-dir', parsed.dir);
          if (Array.isArray(parsed.columns)) catalog.setAttribute('data-cols', parsed.columns.join(' '));
          if (Array.isArray(parsed.kinds)) {
            var allowedKinds = ['movie', 'show', 'documentary', 'disc'];
            var kinds = parsed.kinds.filter(function (id) { return allowedKinds.indexOf(id) !== -1; });
            var knownKinds = Array.isArray(parsed.kinds_known) ? parsed.kinds_known : [];
            allowedKinds.forEach(function (id) {
              if (knownKinds.indexOf(id) === -1 && kinds.indexOf(id) === -1) kinds.push(id);
            });
            if (kinds.length === 0) kinds = allowedKinds.slice();
            catalog.setAttribute('data-kinds', kinds.join(' '));
            catalog.querySelectorAll('[data-kind-filter]').forEach(function (box) {
              box.checked = kinds.indexOf(box.getAttribute('data-kind-filter')) !== -1;
            });
          }
          if (Array.isArray(parsed.categories)) {
            var allowedCats = Array.prototype.map.call(catalog.querySelectorAll('[data-category-filter]'), function (box) {
              return box.getAttribute('data-category-filter');
            }).filter(Boolean);
            var cats = parsed.categories.filter(function (id) { return allowedCats.indexOf(id) !== -1; });
            var known = Array.isArray(parsed.categories_known) ? parsed.categories_known : [];
            allowedCats.forEach(function (id) {
              if (known.indexOf(id) === -1 && cats.indexOf(id) === -1) cats.push(id);
            });
            if (cats.length === 0) cats = allowedCats;
            catalog.setAttribute('data-categories', cats.join(' '));
            catalog.querySelectorAll('[data-category-filter]').forEach(function (box) {
              box.checked = cats.indexOf(box.getAttribute('data-category-filter')) !== -1;
            });
          }
          if (parsed.poster_sort === 'title' || parsed.poster_sort === 'year' || parsed.poster_sort === 'rating' || parsed.poster_sort === 'added' || parsed.poster_sort === 'personal' || parsed.poster_sort === 'format') {
            catalog.setAttribute('data-poster-sort', parsed.poster_sort);
          }
          if (parsed.poster_dir === 'asc' || parsed.poster_dir === 'desc') {
            catalog.setAttribute('data-poster-dir', parsed.poster_dir);
          }
          if (parsed.genre_sort === 'alpha' || parsed.genre_sort === 'count') {
            catalog.setAttribute('data-genre-sort', parsed.genre_sort);
          }
          if (parsed.browse === 'list' || parsed.browse === 'poster') {
            catalog.setAttribute('data-browse', parsed.browse);
          }
          var pictureOk = { all: true, '3d': true, flat: true, '4k': true, uhd: true, '1080p': true, bluray: true, dvd: true };
          if (pictureOk[parsed.picture]) catalog.setAttribute('data-picture', parsed.picture);
          syncWatchMode();
          if (!genreFocusNow) {
            var nextView = catalog.getAttribute('data-view') || 'poster';
            if (nextView !== (catalog.getAttribute('data-view-rendered') || '')) {
              catalogPersistScroll(catalog.getAttribute('data-view-rendered') || '');
              catalogSave();
              window.location.reload();
              return;
            }
          }
        }
      }
    } catch (e) {}
    catalog.setAttribute('data-watched', 'yes no');
    allowKey = null;
    syncPosterSort();
    syncPictureFilter();
    syncWatchMode();
    syncGenreSort();
    syncGenreLinks();
    catalogToolbarSync();
    if ((catalog.getAttribute('data-poster-sort') || 'title') !== initialPosterSort
        || (catalog.getAttribute('data-poster-dir') || 'asc') !== initialPosterDir) {
      applyPosterSort();
    }
    if ((catalog.getAttribute('data-genre-sort') || 'alpha') !== initialGenreSort) {
      sortGenreIndex();
    }
    bindSectionNav();
    indexCatalog();
    applySearch();
    if (lockListColumns()) listLayoutLocked = true;
    catalogRestoreOpen();
    catalogRestoreScroll();
  }

  function overlayOpen(name) {
    var el = document.querySelector('[data-overlay="' + name + '"]');
    if (!el) return;
    document.querySelectorAll('[data-overlay]').forEach(function (item) {
      item.hidden = item !== el;
    });
    el.hidden = false;
    document.body.classList.add('overlay-open');
    var close = el.querySelector('.overlay-close');
    if (close) close.focus();
  }

  function overlayClose(el) {
    if (!el) {
      document.querySelectorAll('[data-overlay]').forEach(function (item) {
        item.hidden = true;
      });
      document.body.classList.remove('overlay-open');
      return;
    }
    el.hidden = true;
    if (!document.querySelector('[data-overlay]:not([hidden])')) {
      document.body.classList.remove('overlay-open');
    }
  }

  function fillPosterOverlay(btn) {
    var img = document.querySelector('[data-poster-overlay-img]');
    var fallback = document.querySelector('[data-poster-overlay-fallback]');
    var initial = document.querySelector('[data-poster-overlay-initial]');
    var title = document.querySelector('[data-poster-overlay-title]');
    var caption = document.querySelector('[data-poster-overlay-caption]');
    var src = btn.getAttribute('data-poster-src') || '';
    var label = btn.getAttribute('data-poster-title') || '';
    if (title) title.textContent = label;
    if (caption) caption.textContent = btn.getAttribute('data-poster-caption') || '';
    if (initial) initial.textContent = btn.getAttribute('data-poster-initial') || '?';
    if (img && src) {
      img.src = src;
      img.alt = label;
      img.hidden = false;
      if (fallback) fallback.hidden = true;
    } else {
      if (img) {
        img.removeAttribute('src');
        img.hidden = true;
      }
      if (fallback) fallback.hidden = false;
    }
  }

  function setText(selector, value) {
    document.querySelectorAll(selector).forEach(function (node) {
      node.textContent = value;
    });
  }

  function scanIsStopping(data) {
    if (!data) return false;
    return !!(data.cancel_requested) || data.phase === 'stopping';
  }

  function pageScanCatalog() {
    return (scanPanel && scanPanel.getAttribute('data-scan-catalog')) || 'video';
  }

  function statusScanCatalog(data) {
    if (data && data.state === 'running') {
      return data.catalog === 'music' ? 'music' : 'video';
    }
    return pageScanCatalog();
  }

  function catalogTitle(cat) {
    return cat === 'music' ? 'Music' : 'Video';
  }

  function catalogNoun(cat) {
    return cat === 'music' ? 'music' : 'video';
  }

  function scanStateLabel(state, data) {
    if (scanIsStopping(data) && state === 'running') return 'Stopping';
    if (state === 'running') return 'In progress';
    if (state === 'done') return 'Done';
    if (state === 'stopped') return 'Stopped';
    if (state === 'error') return 'Failed';
    return 'Ready';
  }

  function scanTitleLabel(state, data) {
    var name = catalogTitle(statusScanCatalog(data));
    var noun = catalogNoun(statusScanCatalog(data));
    if (scanIsStopping(data) && state === 'running') return 'Stopping ' + noun + ' scan';
    if (state === 'running') return 'Scanning ' + noun;
    if (state === 'done') return name + ' scan finished';
    if (state === 'stopped') return name + ' scan stopped';
    if (state === 'error') return name + ' scan failed';
    return name + ' scan';
  }

  function elapsedLabel(startedAt) {
    var start = Number(startedAt || 0);
    if (!start) return '—';
    var sec = Math.max(0, Math.floor(Date.now() / 1000) - start);
    var hrs = Math.floor(sec / 3600);
    var mins = Math.floor((sec % 3600) / 60);
    var rem = sec % 60;
    if (hrs > 0) return hrs + 'h ' + mins + 'm';
    if (mins > 0) return mins + 'm ' + rem + 's';
    return rem + 's';
  }

  var scanLive = document.querySelector('[data-scan-live]');
  var scanPanel = document.querySelector('[data-scan-panel]');
  var grokPanel = document.querySelector('[data-grok-panel]');
  var lastScanState = '';
  var lastScanKind = 'tmdb';
  var lastScanPaused = false;
  var scanPumping = false;
  var scanStartPending = false;
  var scanEpoch = 0;
  var grokPumping = false;
  var scanStopRequested = false;
  var grokStopRequested = false;
  var scanGroupKey = '';
  var detailReloadAfterScan = false;
  var scanPollTimer = 0;
  var scanPollBusy = false;
  var scanPollQueued = false;
  var scanWatchActive = false;
  var scanChannel = null;

  function scanRunUrl() {
    if (scanLive && scanLive.getAttribute('data-scan-run-url')) {
      return scanLive.getAttribute('data-scan-run-url');
    }
    if (scanPanel && scanPanel.getAttribute('data-scan-run-url')) {
      return scanPanel.getAttribute('data-scan-run-url');
    }
    return '';
  }

  function grokRunUrl() {
    if (scanLive && scanLive.getAttribute('data-grok-run-url')) {
      return scanLive.getAttribute('data-grok-run-url');
    }
    if (grokPanel && grokPanel.getAttribute('data-grok-run-url')) {
      return grokPanel.getAttribute('data-grok-run-url');
    }
    return '';
  }

  function activityBusy() {
    return lastScanState === 'running';
  }

  function restartCssSpin(el) {
    if (!el) return;
    el.classList.remove('is-spinning');
    void el.offsetWidth;
    el.classList.add('is-spinning');
  }

  function scanPollStop() {
    if (!scanPollTimer) return;
    clearTimeout(scanPollTimer);
    scanPollTimer = 0;
  }

  function scanPollAgain(ms) {
    if (document.hidden || scanPollTimer) return;
    scanPollTimer = setTimeout(function () {
      scanPollTimer = 0;
      pollScan();
    }, ms);
  }

  function scanBroadcast(active) {
    if (!scanChannel) return;
    try { scanChannel.postMessage({ active: !!active }); } catch (e) {}
  }

  // Idle pages ask once. A one-second check continues only while a scan is
  // running, and stops when the tab is hidden. Other tabs hear the change
  // instead of polling on their own.
  function scanWatchSet(active) {
    active = !!active;
    var changed = active !== scanWatchActive;
    scanWatchActive = active;
    if (!active) {
      scanPollStop();
      if (changed) scanBroadcast(false);
      return;
    }
    if (changed) scanBroadcast(true);
    scanPollAgain(1000);
  }

  function setLiveActive(active, message) {
    if (scanLive) {
      scanLive.hidden = !active;
      scanLive.setAttribute('aria-label', active ? (message || 'Scan in progress') : 'Scan idle');
    }
    scanWatchSet(active);
    document.body.classList.toggle('scan-running', active);
    var barSpin = document.querySelector('[data-scan-bar-spin]');
    if (barSpin) barSpin.hidden = !active;
    if (active) {
      restartCssSpin(scanLive ? scanLive.querySelector('.scan-live-ring') : null);
      restartCssSpin(barSpin);
    } else {
      var ring = scanLive ? scanLive.querySelector('.scan-live-ring') : null;
      if (ring) ring.classList.remove('is-spinning');
      if (barSpin) barSpin.classList.remove('is-spinning');
    }
    var launchWrap = document.querySelector('[data-scan-launch-wrap]');
    if (launchWrap) launchWrap.hidden = active;
    var grokLaunch = document.querySelector('[data-grok-launch-wrap]');
    if (grokLaunch) grokLaunch.hidden = active;
  }

  function setOverlayKind(kind, data) {
    var tmdbStats = document.querySelector('[data-overlay-stats="tmdb"]');
    var grokStats = document.querySelector('[data-overlay-stats="grok"]');
    if (tmdbStats) tmdbStats.hidden = kind === 'grok';
    if (grokStats) grokStats.hidden = kind !== 'grok';
    // Continue visibility is owned by paintScan / paintGrok (paused flag).
    var link = document.querySelector('[data-scan-overlay-link]');
    if (link && scanLive) {
      if (kind === 'grok') {
        link.href = scanLive.getAttribute('data-grok-page-url') || link.href;
        link.textContent = 'Open video scan page';
      } else {
        var cat = statusScanCatalog(data || {});
        if (cat === 'music') {
          link.href = scanLive.getAttribute('data-music-scan-page-url') || scanLive.getAttribute('data-scan-page-url') || link.href;
          link.textContent = 'Open music scan page';
        } else {
          link.href = scanLive.getAttribute('data-scan-page-url') || link.href;
          link.textContent = 'Open video scan page';
        }
      }
    }
  }

  function grokUiEnabled() {
    var toggle = document.querySelector('[data-grok-toggle]');
    return !!(toggle && toggle.checked);
  }

  function setGrokDependentUi(on) {
    on = !!on;
    document.querySelectorAll('[data-grok-dependent]').forEach(function (el) {
      if (on) el.removeAttribute('hidden');
      else el.setAttribute('hidden', 'hidden');
    });
    var pause = document.querySelector('[data-grok-pause-toggle]');
    if (pause) {
      pause.disabled = !on;
    }
    document.querySelectorAll('[data-grok-hint-on]').forEach(function (el) {
      el.hidden = !on;
    });
    document.querySelectorAll('[data-grok-hint-off]').forEach(function (el) {
      el.hidden = on;
    });
  }

  function paintScan(data) {
    if (!data) return;
    var state = data.state || 'idle';
    var stopping = scanIsStopping(data) && state === 'running';
    var running = state === 'running';
    var active = running;
    var found = Number(data.found || 0);
    var pending = Number(data.pending || 0);
    var lookups = Number(data.lookups || 0);
    var unmatched = Number(data.unmatched || 0);
    var unidentified = Number(data.unidentified || 0);
    var processed = Number(data.processed || 0);
    var total = Number(data.total || 0);
    var message = data.message || '';
    var phase = data.phase || '';
    var titleState = state;
    var titleData = data;
    if (!running && scanPanel) {
      var pageCat = pageScanCatalog();
      var statusCat = data.catalog === 'music' ? 'music' : 'video';
      if (statusCat !== pageCat) {
        message = scanPanel.getAttribute('data-scan-idle') || message;
        titleState = 'idle';
        titleData = { state: 'idle', catalog: pageCat };
      }
    }

    lastScanKind = 'tmdb';
    var noun = catalogNoun(statusScanCatalog(titleData));
    setLiveActive(active, message || (stopping ? ('Stopping ' + noun + ' scan') : (catalogTitle(statusScanCatalog(data)) + ' scan in progress')));
    setOverlayKind('tmdb', data);

    setText('[data-scan-kicker]', scanStateLabel(titleState, titleData));
    setText('[data-scan-title]', scanTitleLabel(titleState, titleData));
    setText('[data-scan-message]', message);
    setText('[data-scan-found]', String(found));
    setText('[data-scan-pending]', String(pending));
    setText('[data-scan-lookups]', String(lookups));
    setText('[data-scan-matched]', String(data.matched || found));
    setText('[data-scan-unmatched]', String(unmatched));
    setText('[data-scan-unidentified]', String(unidentified));

    var bar = document.querySelector('[data-scan-bar]');
    var barWrap = bar ? bar.parentElement : null;
    if (bar && barWrap) {
      var pct = 0;
      var indeterminate = running && !stopping && ((phase === 'walk' && total === 0) || (phase === 'lookup' && pending === 0 && lookups === 0));
      barWrap.classList.toggle('is-indeterminate', indeterminate);
      if (phase === 'walk' && total === 0) {
        pct = 0;
      } else if (phase === 'grok') {
        var grokQueued = Number(data.grok_queued || 0);
        var grokAttempted = Number(data.grok_attempted || 0);
        pct = grokQueued > 0 ? Math.min(100, Math.round((grokAttempted / grokQueued) * 100)) : 0;
      } else if (phase === 'lookup' || phase === 'stopping') {
        if (pending > 0) {
          pct = Math.min(99, Math.round((Math.min(pending, lookups) / pending) * 100));
        } else if (total > 0) {
          pct = Math.min(99, Math.round((processed / total) * 100));
        }
      } else if (total > 0) {
        pct = Math.min(100, Math.round((processed / total) * 100));
      }
      if (state === 'done' || state === 'stopped') pct = 100;
      if (indeterminate) pct = 30;
      bar.style.width = pct + '%';
    }

    var stopBtn = document.querySelector('[data-scan-stop-btn]');
    if (stopBtn) {
      if (!running) {
        stopBtn.hidden = true;
        stopBtn.disabled = false;
        stopBtn.textContent = 'Stop ' + catalogNoun(statusScanCatalog(data)) + ' scan';
        scanStopRequested = false;
      } else if (stopping || scanStopRequested) {
        stopBtn.hidden = false;
        stopBtn.disabled = true;
        stopBtn.textContent = 'Stopping…';
      } else {
        stopBtn.hidden = false;
        stopBtn.disabled = false;
        stopBtn.textContent = 'Stop ' + catalogNoun(statusScanCatalog(data)) + ' scan';
      }
    }

    setText('[data-scan-overlay-kicker]', scanStateLabel(state, data));
    setText('[data-scan-overlay-title]', stopping ? ('Stopping ' + noun + ' scan') : (running ? (catalogTitle(statusScanCatalog(data)) + ' scan in progress') : scanTitleLabel(state, data)));
    setText('[data-scan-overlay-message]', message || (running ? 'Working…' : ('No ' + noun + ' scan is running.')));
    setText('[data-scan-overlay-found]', String(found));
    setText('[data-scan-overlay-pending]', String(pending));
    setText('[data-scan-overlay-lookups]', String(lookups));
    setText('[data-scan-overlay-unmatched]', String(unmatched));
    setText('[data-scan-overlay-unidentified]', String(unidentified));
    setText('[data-scan-overlay-files]', total > 0 ? (processed + ' / ' + total) : (processed > 0 ? String(processed) : '—'));
    setText('[data-scan-overlay-elapsed]', running || state === 'done' || state === 'stopped'
      ? elapsedLabel(data.started_at)
      : '—');
    setText('[data-scan-grok-matched]', String(data.grok_matched || 0));
    setText('[data-scan-grok-attempted]', String(data.grok_attempted || 0));
    setText('[data-scan-grok-left]', String(data.grok_left || 0));
    setText('[data-scan-overlay-grok-matched]', String(data.grok_matched || 0));
    setText('[data-scan-overlay-grok-attempted]', String(data.grok_attempted || 0));
    setText('[data-scan-overlay-grok-left]', String(data.grok_left || 0));
    var grokCost = data.grok_cost_label || '$0.0000';
    setText('[data-scan-grok-cost]', grokCost);
    setText('[data-scan-overlay-grok-cost]', grokCost);

    var grokOn = typeof data.grok_enabled === 'boolean' ? data.grok_enabled : grokUiEnabled();
    setGrokDependentUi(grokOn);

    var showWait = grokOn && running && !stopping && !scanStopRequested && !!data.paused;
    document.querySelectorAll('[data-grok-wait-actions]').forEach(function (el) {
      el.classList.toggle('is-visible', showWait);
      if (showWait) el.removeAttribute('hidden');
      else el.setAttribute('hidden', 'hidden');
    });

    var grokToggle = document.querySelector('[data-grok-toggle]');
    if (grokToggle && typeof data.grok_enabled === 'boolean' && grokToggle !== document.activeElement) {
      grokToggle.checked = data.grok_enabled;
    }
    var grokPauseToggle = document.querySelector('[data-grok-pause-toggle]');
    if (grokPauseToggle && typeof data.grok_pause === 'boolean' && grokPauseToggle !== document.activeElement) {
      grokPauseToggle.checked = data.grok_pause;
    }

    if (detailReloadAfterScan && (state === 'done' || state === 'stopped')) {
      detailReloadAfterScan = false;
      if (!(data && data.catalog_unchanged)) {
        window.location.reload();
        return;
      }
    }

    lastScanState = state;
    lastScanKind = 'tmdb';
    lastScanPaused = running && !!data.paused;
  }

  function paintGrok(data) {
    if (!data) return;
    var state = data.state || 'idle';
    var running = state === 'running';
    var stopping = running && !!(data.cancel_requested);
    var message = data.message || '';
    lastScanKind = 'grok';
    lastScanState = state;
    setLiveActive(running, message || (stopping ? 'Stopping Grok' : 'Grok resolve in progress'));
    setOverlayKind('grok', data);

    setText('[data-grok-kicker]', stopping ? 'Stopping' : (state === 'running' ? 'In progress' : (state === 'done' ? 'Done' : (state === 'stopped' ? 'Stopped' : (state === 'error' ? 'Failed' : 'Ready')))));
    setText('[data-grok-title]', stopping ? 'Stopping' : (running ? 'Resolving unmatched' : (state === 'done' ? 'Grok finished' : (state === 'stopped' ? 'Grok stopped' : (state === 'error' ? 'Grok failed' : 'Resolve unmatched (Grok)')))));
    setText('[data-grok-message]', message);
    setText('[data-grok-matched]', String(data.matched || 0));
    setText('[data-grok-attempted]', String(data.attempted || 0));
    setText('[data-grok-pending]', String(data.pending || 0));
    setText('[data-grok-low]', String(data.skipped_low_confidence || 0));
    setText('[data-grok-invalid]', String(data.invalid_rejected || 0));
    setText('[data-grok-errors]', String(data.errors || 0));

    setText('[data-scan-overlay-kicker]', stopping ? 'Stopping' : (running ? 'In progress' : (state === 'done' ? 'Done' : (state === 'stopped' ? 'Stopped' : (state === 'error' ? 'Failed' : 'Grok')))));
    setText('[data-scan-overlay-title]', stopping ? 'Stopping Grok' : (running ? 'Grok resolve' : (state === 'done' ? 'Grok finished' : (state === 'stopped' ? 'Grok stopped' : (state === 'error' ? 'Grok failed' : 'Grok resolve')))));
    setText('[data-scan-overlay-message]', message || (running ? 'Resolving unmatched titles…' : 'No Grok resolve is running.'));
    setText('[data-grok-overlay-matched]', String(data.matched || 0));
    setText('[data-grok-overlay-attempted]', String(data.attempted || 0));
    setText('[data-grok-overlay-pending]', String(data.pending || 0));
    setText('[data-grok-overlay-low]', String(data.skipped_low_confidence || 0));
    setText('[data-grok-overlay-invalid]', String(data.invalid_rejected || 0));
    setText('[data-grok-overlay-errors]', String(data.errors || 0));
    setText('[data-grok-overlay-elapsed]', running || state === 'done' || state === 'stopped' || state === 'error'
      ? elapsedLabel(data.started_at)
      : '—');

    var stopBtn = document.querySelector('[data-grok-stop-btn]');
    if (stopBtn) {
      if (!running) {
        stopBtn.hidden = true;
        stopBtn.disabled = false;
        stopBtn.textContent = 'Stop Grok';
        grokStopRequested = false;
      } else if (stopping || grokStopRequested) {
        stopBtn.hidden = false;
        stopBtn.disabled = true;
        stopBtn.textContent = 'Stopping…';
      } else {
        stopBtn.hidden = false;
        stopBtn.disabled = false;
        stopBtn.textContent = 'Stop Grok';
      }
    }
    var showWait = running && !stopping && !grokStopRequested && !!data.paused;
    document.querySelectorAll('[data-grok-wait-actions]').forEach(function (el) {
      el.classList.toggle('is-visible', showWait);
      if (showWait) el.removeAttribute('hidden');
      else el.setAttribute('hidden', 'hidden');
    });
  }

  function paintLive(data) {
    if (!data) return;
    if ((data.kind || 'tmdb') === 'grok') {
      paintGrok(data);
    } else {
      paintScan(data);
    }
  }

  function pumpScan(start, resumePause) {
    var runUrl = scanRunUrl();
    if (!runUrl || scanPumping) return;
    if (start && scanPanel && scanPanel.getAttribute('data-scan-enabled') === '0') return;
    var starting = !!start;
    if (start) {
      var mode = typeof start === 'string' ? start : ((scanPanel && scanPanel.getAttribute('data-scan-start')) || 'retry');
      if (mode === '1' || mode === 'true') mode = 'retry';
      if (mode !== 'unidentified') mode = 'retry';
      runUrl += (runUrl.indexOf('?') >= 0 ? '&' : '?') + 'start=1&mode=' + encodeURIComponent(mode);
      if (scanGroupKey) {
        runUrl += '&group=' + encodeURIComponent(scanGroupKey);
        scanGroupKey = '';
      }
    }
    if (resumePause) {
      runUrl += (runUrl.indexOf('?') >= 0 ? '&' : '?') + 'continue=1';
    }
    if (starting) {
      scanEpoch += 1;
      scanStartPending = true;
    }
    var epoch = scanEpoch;
    scanPumping = true;
    fetch(runUrl, { method: 'POST', credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (epoch !== scanEpoch) {
          scanPumping = false;
          return;
        }
        paintLive(data);
        scanPumping = false;
        if (starting) scanStartPending = false;
        if (data && data.blocked) {
          paintLive(data);
          return;
        }
        if (data && data.already_running) {
          paintLive(data);
          return;
        }
        if (data && data.unsupported) {
          lastScanState = data.state || 'idle';
          return;
        }
        var state = data && data.state;
        var kind = data && data.kind;
        if (data && data.paused) {
          return;
        }
        if (kind === 'grok') {
          if (state === 'running' && !grokPumping) pumpGrok();
          return;
        }
        if (state === 'running' && !data.busy) {
          pumpScan();
          return;
        }
        if (state === 'running' && data.busy) {
          setTimeout(function () {
            if (lastScanState === 'running' && lastScanKind === 'tmdb' && !lastScanPaused && !scanStopRequested) pumpScan();
          }, 400);
        }
      })
      .catch(function () {
        scanPumping = false;
        if (epoch !== scanEpoch) return;
        if (starting) scanStartPending = false;
        setTimeout(function () {
          if (lastScanState === 'running' && lastScanKind === 'tmdb' && !lastScanPaused && !scanStopRequested) pumpScan();
        }, 1500);
      });
  }

  function pumpGrok(start) {
    var runUrl = grokRunUrl();
    if (!runUrl || grokPumping) return;
    if (grokStopRequested && !start) return;
    if (start) {
      grokStopRequested = false;
      runUrl += (runUrl.indexOf('?') >= 0 ? '&' : '?') + 'start=1';
    }
    grokPumping = true;
    fetch(runUrl, { method: 'POST', credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        grokPumping = false;
        if (data && data.blocked) {
          paintLive(data);
          return;
        }
        paintLive(data);
        var state = data && data.state;
        var kind = data && data.kind;
        if (kind === 'tmdb') {
          if (state === 'running' && !scanPumping) pumpScan();
          return;
        }
        if (scanStopRequested || grokStopRequested || (data && data.cancel_requested) || state === 'stopped') {
          return;
        }
        if (data && data.paused) {
          return;
        }
        if (state === 'running' && !data.busy) {
          pumpGrok();
          return;
        }
        if (state === 'running' && data.busy) {
          setTimeout(function () {
            if (!grokStopRequested && lastScanState === 'running' && lastScanKind === 'grok') pumpGrok();
          }, 400);
        }
      })
      .catch(function () {
        grokPumping = false;
        setTimeout(function () {
          if (!grokStopRequested && lastScanState === 'running' && lastScanKind === 'grok') pumpGrok();
        }, 1500);
      });
  }

  function pollScan() {
    if (!scanLive || document.hidden) return;
    var url = scanLive.getAttribute('data-scan-status-url');
    if (!url) return;
    if (scanPollBusy) {
      scanPollQueued = true;
      return;
    }
    scanPollBusy = true;
    var epoch = scanEpoch;
    fetch(url, { cache: 'no-store', credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (epoch !== scanEpoch) {
          if (scanWatchActive) scanPollAgain(1000);
          return;
        }
        if (scanStartPending && (!data || data.state !== 'running')) {
          scanPollAgain(1000);
          return;
        }
        paintLive(data);
        if (!data || data.state !== 'running') return;
        if (data.paused || scanStopRequested) return;
        if ((data.kind || 'scan') === 'grok') {
          if (!grokPumping && !data.cancel_requested && !grokStopRequested) pumpGrok();
        } else if (!scanPumping) {
          pumpScan();
        }
      })
      .catch(function () {
        if (scanWatchActive || scanStartPending) scanPollAgain(3000);
      })
      .then(function () {
        scanPollBusy = false;
        if (!scanPollQueued) return;
        scanPollQueued = false;
        pollScan();
      });
  }

  if (scanLive) {
    try {
      scanChannel = new BroadcastChannel('media-informant-scan');
      scanChannel.onmessage = function () {
        if (!document.hidden) pollScan();
      };
    } catch (e) {}
    document.addEventListener('visibilitychange', function () {
      if (!document.hidden) pollScan();
    });
    window.addEventListener('pageshow', function (event) {
      if (event.persisted && !document.hidden) pollScan();
    });
    pollScan();
  }

  if (scanPanel && scanPanel.getAttribute('data-scan-start')) {
    setLiveActive(true, 'Scan in progress');
    lastScanState = 'running';
    pumpScan(scanPanel.getAttribute('data-scan-start'));
  }

  document.querySelectorAll('[data-group-rescan]').forEach(function (btn) {
    btn.addEventListener('click', function (event) {
      event.preventDefault();
      if (activityBusy()) {
        overlayOpen('scan');
        setText('[data-scan-overlay-message]', 'A scan is already running.');
        return;
      }
      var menu = btn.closest('[data-menu]');
      if (menu) {
        var panel = menu.querySelector('[data-menu-panel]');
        var toggle = menu.querySelector('[data-menu-btn]');
        if (panel) panel.hidden = true;
        if (toggle) toggle.setAttribute('aria-expanded', 'false');
      }
      scanGroupKey = btn.getAttribute('data-group-rescan') || '';
      if (document.querySelector('[data-group-detail]')) detailReloadAfterScan = true;
      var label = btn.getAttribute('data-group-rescan-label') || 'this series';
      var startMsg = 'Re-scanning ' + label + '…';
      lastScanKind = 'tmdb';
      lastScanState = 'running';
      setLiveActive(true, startMsg);
      setText('[data-scan-overlay-kicker]', 'In progress');
      setText('[data-scan-overlay-title]', 'Scanning video');
      setText('[data-scan-overlay-message]', startMsg);
      setText('[data-scan-message]', startMsg);
      overlayOpen('scan');
      pumpScan('retry');
    });
  });

  document.querySelectorAll('[data-scan-launch]').forEach(function (btn) {
    btn.addEventListener('click', function (event) {
      if (!window.fetch) return;
      event.preventDefault();
      if (btn.disabled || btn.getAttribute('aria-disabled') === 'true') return;
      if (scanPanel && scanPanel.getAttribute('data-scan-enabled') === '0') return;
      if (activityBusy()) {
        overlayOpen('scan');
        setText('[data-scan-overlay-message]', 'A scan is already running.');
        return;
      }
      var mode = btn.getAttribute('data-scan-launch') || 'retry';
      if (scanPanel) scanPanel.setAttribute('data-scan-start', mode);
      var startMsg = 'Starting ' + catalogNoun(pageScanCatalog()) + ' scan…';
      lastScanKind = 'tmdb';
      lastScanState = 'running';
      setLiveActive(true, startMsg);
      setText('[data-scan-overlay-kicker]', 'In progress');
      setText('[data-scan-overlay-title]', 'Scanning ' + catalogNoun(pageScanCatalog()));
      setText('[data-scan-overlay-message]', startMsg);
      setText('[data-scan-message]', startMsg);
      pumpScan(mode);
    });
  });

  if (grokPanel && grokPanel.getAttribute('data-grok-start') === '1') {
    lastScanKind = 'grok';
    lastScanState = 'running';
    setLiveActive(true, 'Starting Grok resolve…');
    pumpGrok(true);
  }

  document.querySelectorAll('[data-grok-launch]').forEach(function (btn) {
    btn.addEventListener('click', function (event) {
      if (!window.fetch) return;
      event.preventDefault();
      if (activityBusy() && lastScanKind === 'tmdb') {
        overlayOpen('scan');
        return;
      }
      lastScanKind = 'grok';
      lastScanState = 'running';
      setLiveActive(true, 'Starting Grok resolve…');
      pumpGrok(true);
    });
  });

  document.querySelectorAll('[data-grok-continue]').forEach(function (grokContinue) {
    grokContinue.addEventListener('click', function (event) {
      event.preventDefault();
      if (scanStopRequested || grokStopRequested) return;
      pumpScan(false, true);
    });
  });

  var grokToggle = document.querySelector('[data-grok-toggle]');
  var grokToggleUrl = scanPanel ? scanPanel.getAttribute('data-grok-toggle-url') : '';
  if (grokToggle) {
    setGrokDependentUi(grokToggle.checked);
  } else {
    setGrokDependentUi(false);
  }
  if (grokToggle && grokToggleUrl) {
    grokToggle.addEventListener('change', function () {
      setGrokDependentUi(grokToggle.checked);
      fetch(grokToggleUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        credentials: 'same-origin',
        body: JSON.stringify({ enabled: grokToggle.checked ? '1' : '0' })
      }).then(function (r) { return r.json(); }).then(function (data) {
        if (data && typeof data.enabled === 'boolean') {
          grokToggle.checked = data.enabled;
          setGrokDependentUi(data.enabled);
        }
      }).catch(function () {});
    });
  }

  var grokPauseToggle = document.querySelector('[data-grok-pause-toggle]');
  var grokPauseUrl = scanPanel ? scanPanel.getAttribute('data-grok-pause-url') : '';
  if (grokPauseToggle && grokPauseUrl) {
    grokPauseToggle.addEventListener('change', function () {
      fetch(grokPauseUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        credentials: 'same-origin',
        body: JSON.stringify({ enabled: grokPauseToggle.checked ? '1' : '0' })
      }).then(function (r) { return r.json(); }).then(function (data) {
        if (data && typeof data.pause === 'boolean') grokPauseToggle.checked = data.pause;
        paintLive(data);
        if (data && data.pause === false && (data.state || lastScanState) === 'running' && !scanStopRequested) {
          pumpScan(false);
        }
      }).catch(function () {});
    });
  }

  var scanOptionsUrl = scanPanel ? scanPanel.getAttribute('data-scan-options-url') : '';
  if (scanOptionsUrl) {
    document.querySelectorAll('[data-scan-option]').forEach(function (box) {
      box.addEventListener('change', function () {
        var payload = {};
        document.querySelectorAll('[data-scan-option]').forEach(function (item) {
          var key = item.getAttribute('data-scan-option');
          if (key) payload[key] = item.checked ? 1 : 0;
        });
        fetch(scanOptionsUrl, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          credentials: 'same-origin',
          body: JSON.stringify(payload)
        }).then(function (r) { return r.json(); }).then(function (data) {
          if (!data || !data.lookup_targets) return;
          document.querySelectorAll('[data-scan-option]').forEach(function (item) {
            var key = item.getAttribute('data-scan-option');
            if (key && typeof data.lookup_targets[key] === 'boolean') {
              item.checked = data.lookup_targets[key];
            }
          });
        }).catch(function () {});
      });
    });
  }

  var grokStopForm = document.querySelector('[data-grok-stop]');
  if (grokStopForm) {
    grokStopForm.addEventListener('submit', function (event) {
      if (!window.fetch) return;
      event.preventDefault();
      grokStopRequested = true;
      var stopBtn = document.querySelector('[data-grok-stop-btn]');
      if (stopBtn) {
        stopBtn.disabled = true;
        stopBtn.textContent = 'Stopping…';
      }
      setText('[data-grok-kicker]', 'Stopping');
      setText('[data-grok-title]', 'Stopping');
      setText('[data-grok-message]', 'Stop requested. Finishing the current Grok batch…');
      fetch(grokStopForm.action, { method: 'POST', headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          paintLive(data);
        })
        .catch(function () {});
    });
  }

  var stopForm = document.querySelector('[data-scan-stop]');
  if (stopForm) {
    stopForm.addEventListener('submit', function (event) {
      if (!window.fetch) return;
      event.preventDefault();
      scanStopRequested = true;
      var stopBtn = document.querySelector('[data-scan-stop-btn]');
      if (stopBtn) {
        stopBtn.disabled = true;
        stopBtn.textContent = 'Stopping…';
      }
      var noun = catalogNoun(pageScanCatalog());
      setText('[data-scan-kicker]', 'Stopping');
      setText('[data-scan-title]', 'Stopping ' + noun + ' scan');
      setText('[data-scan-message]', 'Stop requested. Finishing the current ' + noun + ' step…');
      fetch(stopForm.action, { method: 'POST', headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          paintLive(data);
          if (!scanPumping) pumpScan();
        })
        .catch(function () {
          if (!scanPumping) pumpScan();
        });
    });
  }

  document.addEventListener('click', function (event) {
    var dismiss = event.target.closest('[data-overlay-dismiss]');
    if (dismiss) {
      overlayClose(dismiss.closest('[data-overlay]'));
      return;
    }
    var about = event.target.closest('[data-about-open]');
    if (about) {
      event.preventDefault();
      overlayOpen('about');
      return;
    }
    var live = event.target.closest('[data-scan-live]');
    if (live) {
      event.preventDefault();
      overlayOpen('scan');
      pollScan();
      return;
    }
    var poster = event.target.closest('[data-poster-open]');
    if (poster) {
      event.preventDefault();
      event.stopPropagation();
      fillPosterOverlay(poster);
      overlayOpen('poster');
      return;
    }
    var discRemove = event.target.closest('[data-disc-remove-open]');
    if (discRemove) {
      event.preventDefault();
      var discMenu = discRemove.closest('[data-menu]');
      if (discMenu) {
        var discPanel = discMenu.querySelector('[data-menu-panel]');
        var discToggle = discMenu.querySelector('[data-menu-btn]');
        if (discPanel) discPanel.hidden = true;
        if (discToggle) {
          discToggle.setAttribute('aria-expanded', 'false');
          discToggle.classList.remove('is-active');
        }
      }
      overlayOpen('disc-remove');
    }
  });

  function discCoverBrand(bytes) {
    if (!bytes || bytes.length < 12) return '';
    if (bytes[0] === 0xFF && bytes[1] === 0xD8 && bytes[2] === 0xFF) return 'jpeg';
    if (bytes[0] === 0x89 && bytes[1] === 0x50 && bytes[2] === 0x4E && bytes[3] === 0x47) return 'png';
    if (bytes[4] === 0x66 && bytes[5] === 0x74 && bytes[6] === 0x79 && bytes[7] === 0x70) {
      return String.fromCharCode(bytes[8], bytes[9], bytes[10], bytes[11]).toLowerCase();
    }
    return '';
  }

  function discCoverSubmit(form) {
    form.setAttribute('data-disc-ready', '1');
    form.submit();
  }

  function discDrawJpeg(img, maxEdge, done) {
    var width = img.naturalWidth || img.width || 0;
    var height = img.naturalHeight || img.height || 0;
    if (width < 1 || height < 1) {
      done(null);
      return;
    }
    var edge = Math.max(width, height);
    if (maxEdge > 0 && edge > maxEdge) {
      var ratio = maxEdge / edge;
      width = Math.max(1, Math.round(width * ratio));
      height = Math.max(1, Math.round(height * ratio));
    }
    var canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    var ctx = canvas.getContext('2d');
    if (!ctx || !canvas.toBlob) {
      done(null);
      return;
    }
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, width, height);
    ctx.drawImage(img, 0, 0, width, height);
    canvas.toBlob(function (blob) {
      if (blob && blob.size > 0 && blob.size <= 8 * 1024 * 1024) {
        done(blob);
        return;
      }
      if (maxEdge === 0) {
        discDrawJpeg(img, 2048, done);
        return;
      }
      if (maxEdge > 1600) {
        discDrawJpeg(img, 1600, done);
        return;
      }
      done(null);
    }, 'image/jpeg', 0.85);
  }

  function discReplaceCover(input, blob) {
    if (!window.DataTransfer || typeof File !== 'function') return false;
    var named = new File([blob], 'cover.jpg', { type: 'image/jpeg' });
    var list = new DataTransfer();
    list.items.add(named);
    input.files = list.files;
    return !!(input.files && input.files.length);
  }

  function discCoverMessage() {
    var ua = navigator.userAgent || '';
    var platform = navigator.platform || '';
    var points = navigator.maxTouchPoints || 0;
    var ios = /iPad|iPhone|iPod/.test(ua) || (platform === 'MacIntel' && points > 1);
    var shell = document.documentElement.getAttribute('data-shell') || '';
    if (ios || shell !== 'desktop') return 'Photo required';
    return 'Select a JPEG or PNG file';
  }

  function discCoverPrompt(form, show) {
    var prompt = form.querySelector('[data-disc-prompt]');
    if (!prompt) return;
    if (!show) {
      prompt.textContent = '';
      prompt.hidden = true;
      return;
    }
    prompt.textContent = discCoverMessage();
    prompt.hidden = false;
  }

  var discCoverForm = document.querySelector('[data-disc-cover]');
  if (discCoverForm) {
    var discCoverName = discCoverForm.querySelector('[data-disc-name]');
    var discCoverInput = discCoverForm.querySelector('[data-disc-file]');
    if (discCoverName && discCoverInput) {
      discCoverInput.addEventListener('change', function () {
        var picked = discCoverInput.files && discCoverInput.files[0];
        var pickedName = picked && picked.name ? picked.name : '';
        discCoverName.textContent = pickedName || 'No photo yet';
        if (pickedName) discCoverName.classList.add('is-set');
        else discCoverName.classList.remove('is-set');
        if (pickedName) discCoverPrompt(discCoverForm, false);
      });
    }
    document.addEventListener('click', function (event) {
      var prompt = discCoverForm.querySelector('[data-disc-prompt]');
      if (!prompt || prompt.hidden) return;
      var node = event.target;
      if (node && node.closest && node.closest('.disc-upload-submit')) return;
      prompt.textContent = '';
      prompt.hidden = true;
    });
  }
  if (discCoverForm) {
    discCoverForm.addEventListener('submit', function (event) {
      if (discCoverForm.getAttribute('data-disc-ready') === '1') return;
      var input = discCoverForm.querySelector('[data-disc-file]');
      var button = discCoverForm.querySelector('[type="submit"]');
      if (!input || !input.files || !input.files.length) {
        event.preventDefault();
        discCoverPrompt(discCoverForm, true);
        return;
      }
      if (!window.FileReader) return;
      var file = input.files[0];
      event.preventDefault();
      discCoverPrompt(discCoverForm, false);
      if (button) button.disabled = true;
      var reader = new FileReader();
      reader.onload = function () {
        var brand = discCoverBrand(new Uint8Array(reader.result || []));
        if (brand === 'jpeg' || brand === 'png') {
          discCoverSubmit(discCoverForm);
          return;
        }
        if (button) button.textContent = 'Converting photo…';
        var url = URL.createObjectURL(file);
        var img = new Image();
        img.onload = function () {
          URL.revokeObjectURL(url);
          discDrawJpeg(img, 0, function (blob) {
            if (blob) {
              try {
                discReplaceCover(input, blob);
              } catch (err) {}
            }
            discCoverSubmit(discCoverForm);
          });
        };
        img.onerror = function () {
          URL.revokeObjectURL(url);
          discCoverSubmit(discCoverForm);
        };
        img.src = url;
      };
      reader.onerror = function () {
        discCoverSubmit(discCoverForm);
      };
      reader.readAsArrayBuffer(file.slice(0, 32));
    });
  }

  var logRoot = document.querySelector('[data-log-console]');
  if (logRoot) {
    var logList = logRoot.querySelector('[data-log-list]');
    var logSeen = {};
    var logEvents = [];
    var logSince = 0;
    var logTimer = null;
    AppLog.feedUrl = logRoot.getAttribute('data-log-feed-url') || '';
    AppLog.writeUrl = logRoot.getAttribute('data-log-write-url') || '';
    AppLog.clearUrl = logRoot.getAttribute('data-log-clear-url') || '';

    function logOpen() {
      return logRoot.classList.contains('is-open');
    }

    function logTime(ts) {
      var d = new Date((Number(ts) || 0) * 1000);
      if (isNaN(d.getTime())) return '--:--:--';
      return String(d.getHours()).padStart(2, '0') + ':'
        + String(d.getMinutes()).padStart(2, '0') + ':'
        + String(d.getSeconds()).padStart(2, '0');
    }

    function logNearBottom() {
      if (!logList) return true;
      return logList.scrollHeight - logList.scrollTop - logList.clientHeight < 24;
    }

    function logAppend(event) {
      if (!logList || !event || !event.message) return;
      var id = String(event.id || event.ts + event.message);
      if (logSeen[id]) return;
      logSeen[id] = true;
      logEvents.push(event);
      var ts = Number(event.ts || 0);
      if (ts > logSince) logSince = ts;
      var follow = logNearBottom();
      var empty = logList.querySelector('.log-console-empty');
      if (empty) empty.remove();
      var li = document.createElement('li');
      if (event.level === 'warn' || event.level === 'error' || event.level === 'debug') {
        li.className = 'is-' + event.level;
      }
      var time = document.createElement('span');
      time.className = 'log-console-time';
      time.textContent = logTime(ts);
      var topic = document.createElement('span');
      topic.className = 'log-console-topic';
      topic.textContent = event.topic || 'app';
      var msg = document.createElement('span');
      msg.className = 'log-console-msg';
      msg.textContent = event.message;
      li.appendChild(time);
      li.appendChild(topic);
      li.appendChild(msg);
      logList.appendChild(li);
      if (follow) logList.scrollTop = logList.scrollHeight;
    }

    function logEmpty() {
      if (!logList || logList.children.length) return;
      var li = document.createElement('li');
      li.className = 'log-console-empty';
      li.textContent = 'No log events yet.';
      logList.appendChild(li);
    }

    function logPull() {
      if (!AppLog.feedUrl) return;
      fetch(AppLog.feedUrl + (AppLog.feedUrl.indexOf('?') >= 0 ? '&' : '?') + 'since=' + encodeURIComponent(String(logSince)), {
        cache: 'no-store',
        credentials: 'same-origin'
      })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          var events = data && data.events ? data.events : [];
          events.forEach(logAppend);
          if (logOpen()) logEmpty();
        })
        .catch(function () {});
    }

    function setLogOpen(open) {
      logRoot.classList.toggle('is-open', open);
      var panel = logRoot.querySelector('.log-console-panel');
      if (panel) panel.hidden = !open;
      logRoot.querySelectorAll('[data-log-toggle]').forEach(function (btn) {
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      });
      if (open) {
        logPull();
        if (!logTimer) logTimer = setInterval(logPull, 2000);
        if (logList) logList.scrollTop = logList.scrollHeight;
      } else if (logTimer) {
        clearInterval(logTimer);
        logTimer = null;
      }
    }

    AppLog.subscribe(logAppend);

    var verboseBtn = logRoot.querySelector('[data-log-verbose]');
    function verboseOn() {
      try {
        return localStorage.getItem('media_log_verbose') === '1';
      } catch (e) {
        return false;
      }
    }
    function setVerbose(on) {
      logRoot.classList.toggle('is-verbose', on);
      if (verboseBtn) {
        verboseBtn.classList.toggle('is-active', on);
        verboseBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
      }
      try { localStorage.setItem('media_log_verbose', on ? '1' : '0'); } catch (e) {}
      document.cookie = 'media_log_verbose=' + (on ? '1' : '0') + ';path=/;max-age=31536000;SameSite=Lax';
    }
    setVerbose(verboseOn());
    if (verboseBtn) {
      verboseBtn.addEventListener('click', function (event) {
        event.preventDefault();
        setVerbose(!logRoot.classList.contains('is-verbose'));
      });
    }

    function logStamp(ts) {
      var d = new Date((Number(ts) || 0) * 1000);
      if (isNaN(d.getTime())) return '---- -- --:--:--';
      function pad(n) { return String(n).padStart(2, '0'); }
      return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate())
        + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds());
    }

    function logFileText() {
      var lines = [];
      logEvents.forEach(function (event) {
        if (!event || !event.message) return;
        lines.push(logStamp(event.ts) + '\t' + (event.level || 'info') + '\t' + (event.topic || 'app') + '\t' + event.message);
      });
      if (!lines.length) return 'No log events yet.\n';
      return lines.join('\n') + '\n';
    }

    var downloadBtn = logRoot.querySelector('[data-log-download]');
    if (downloadBtn) {
      downloadBtn.addEventListener('click', function (event) {
        event.preventDefault();
        var blob = new Blob([logFileText()], { type: 'text/plain;charset=utf-8' });
        var url = URL.createObjectURL(blob);
        var link = document.createElement('a');
        var now = new Date();
        function pad(n) { return String(n).padStart(2, '0'); }
        link.href = url;
        link.download = 'media-informant-log-'
          + now.getFullYear() + pad(now.getMonth() + 1) + pad(now.getDate())
          + '-' + pad(now.getHours()) + pad(now.getMinutes()) + pad(now.getSeconds())
          + '.txt';
        document.body.appendChild(link);
        link.click();
        link.remove();
        setTimeout(function () { URL.revokeObjectURL(url); }, 1500);
      });
    }

    var clearBtn = logRoot.querySelector('[data-log-clear]');
    if (clearBtn) {
      clearBtn.addEventListener('click', function (event) {
        event.preventDefault();
        function wipeView() {
          logSeen = {};
          logEvents = [];
          logSince = Date.now() / 1000;
          if (logList) logList.innerHTML = '';
          logEmpty();
        }
        if (!AppLog.clearUrl) {
          wipeView();
          return;
        }
        fetch(AppLog.clearUrl, { method: 'POST', credentials: 'same-origin', cache: 'no-store' })
          .then(function () { wipeView(); })
          .catch(function () { wipeView(); });
      });
    }

    logRoot.querySelectorAll('[data-log-toggle]').forEach(function (btn) {
      btn.addEventListener('click', function (event) {
        event.preventDefault();
        setLogOpen(!logOpen());
      });
    });
  }

  var groupDetail = document.querySelector('[data-group-detail]');
  if (groupDetail) {
    try { history.scrollRestoration = 'manual'; } catch (e) {}
    var groupScrollTimer = 0;
    function groupScrollKey() {
      return 'media-group-scroll:' + (groupDetail.getAttribute('data-group-detail') || location.search);
    }
    function groupPersistScroll() {
      try {
        sessionStorage.setItem(groupScrollKey(), String(window.scrollY || window.pageYOffset || 0));
      } catch (e) {}
    }
    function groupRestoreScroll() {
      var raw;
      try { raw = sessionStorage.getItem(groupScrollKey()); } catch (e) { return; }
      if (raw == null || raw === '') return;
      var y = parseInt(raw, 10);
      if (!isFinite(y) || y < 1) return;
      function apply() {
        var max = Math.max(0, (document.documentElement.scrollHeight || 0) - window.innerHeight);
        window.scrollTo(0, Math.min(y, max));
      }
      apply();
      requestAnimationFrame(apply);
      window.addEventListener('load', apply, { once: true });
      var n = 0;
      var timer = window.setInterval(function () {
        apply();
        n += 1;
        if (n >= 10) window.clearInterval(timer);
      }, 100);
    }
    window.addEventListener('scroll', function () {
      if (groupScrollTimer) return;
      groupScrollTimer = window.setTimeout(function () {
        groupScrollTimer = 0;
        groupPersistScroll();
      }, 80);
    }, { passive: true });
    window.addEventListener('pagehide', function () { groupPersistScroll(); });
    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'hidden') groupPersistScroll();
    });
    document.querySelectorAll('.group-ep-row').forEach(function (link) {
      link.addEventListener('click', function () { groupPersistScroll(); });
    });
    groupRestoreScroll();
  }

  var toolsPage = document.querySelector('[data-tools-page]');
  if (toolsPage) {
    var toolsTree = toolsPage.querySelector('[data-tools-tree]');
    var toolsSource = toolsPage.querySelector('[data-tools-source]');
    var toolsStatus = toolsPage.querySelector('[data-tools-status]');
    var toolsMenu = document.querySelector('[data-tools-menu]');
    var browseUrl = toolsPage.getAttribute('data-tools-browse-url') || '';
    var renameUrl = toolsPage.getAttribute('data-tools-rename-url') || '';
    var smartPlanUrl = toolsPage.getAttribute('data-tools-smart-plan-url') || '';
    var smartRunUrl = toolsPage.getAttribute('data-tools-smart-run-url') || '';
    var deleteUrl = toolsPage.getAttribute('data-tools-delete-url') || '';
    var menuTarget = null;
    var smartPlans = [];
    var menuTimer = 0;
    var menuFromPress = false;

    function toolsJoin(parent, name) {
      return parent ? parent + '/' + name : name;
    }

    function toolsSetStatus(text, tone) {
      if (!toolsStatus) return;
      toolsStatus.textContent = text || '';
      var failed = tone === 'error';
      toolsStatus.classList.toggle('is-error', failed);
      if (failed && toolsStatus.scrollIntoView) {
        toolsStatus.scrollIntoView({ block: 'center' });
      }
    }

    function toolsRowOf(target) {
      if (!target || !target.children) return null;
      for (var i = 0; i < target.children.length; i++) {
        if (target.children[i].classList && target.children[i].classList.contains('tools-row')) {
          return target.children[i];
        }
      }
      return null;
    }

    function toolsMarkTarget(target) {
      if (!toolsTree) return;
      var rows = toolsTree.querySelectorAll('.tools-row.is-menu-target');
      for (var i = 0; i < rows.length; i++) {
        rows[i].classList.remove('is-menu-target');
        rows[i].removeAttribute('aria-current');
      }
      var row = toolsRowOf(target);
      if (!row) return;
      row.classList.add('is-menu-target');
      row.setAttribute('aria-current', 'true');
    }

    function toolsCloseMenu() {
      toolsMarkTarget(null);
      if (!toolsMenu || toolsMenu.hidden) return;
      toolsMenu.hidden = true;
    }

    function toolsApplyMenu(target) {
      var renameBtn = document.querySelector('[data-tools-rename]');
      var smartBtn = document.querySelector('[data-tools-smart-rename]');
      var deleteBtn = document.querySelector('[data-tools-delete]');
      if (target.hasAttribute('data-tools-file')) {
        if (renameBtn) renameBtn.hidden = true;
        if (smartBtn) smartBtn.hidden = true;
        if (deleteBtn) deleteBtn.hidden = false;
        return !!(deleteBtn && !deleteBtn.hidden);
      }
      var hasMedia = target.getAttribute('data-tools-has-media') === '1';
      var hasFolders = target.getAttribute('data-tools-has-folders') === '1';
      if (renameBtn) renameBtn.hidden = !hasMedia;
      if (smartBtn) smartBtn.hidden = !hasFolders || hasMedia;
      if (deleteBtn) deleteBtn.hidden = true;
      return (renameBtn && !renameBtn.hidden) || (smartBtn && !smartBtn.hidden);
    }

    function toolsSetFlags(li, data) {
      if (!li || !data) return;
      li.setAttribute('data-tools-has-media', data.has_media ? '1' : '0');
      li.setAttribute('data-tools-has-folders', data.has_folders ? '1' : '0');
    }

    function toolsOpenMenu(x, y, folder) {
      if (!toolsMenu || !folder) return;
      if (!toolsApplyMenu(folder)) return;
      menuTarget = folder;
      toolsMarkTarget(folder);
      toolsMenu.hidden = false;
      var pad = 8;
      var w = toolsMenu.offsetWidth;
      var h = toolsMenu.offsetHeight;
      var left = Math.min(Math.max(pad, x), window.innerWidth - w - pad);
      var top = Math.min(Math.max(pad, y), window.innerHeight - h - pad);
      toolsMenu.style.left = left + 'px';
      toolsMenu.style.top = top + 'px';
    }

    function toolsFolderIcon() {
      return '<svg class="tools-icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" d="M3.5 7.5h6l1.5 2H20.5v9.5H3.5z"/><path fill="none" stroke="currentColor" stroke-width="1.8" d="M3.5 9.5V6.8h5.2l1.2 1.7"/></svg>';
    }

    function toolsFileIcon() {
      return '<svg class="tools-icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" d="M7 3.5h7l5 5V20.5H7z"/><path fill="none" stroke="currentColor" stroke-width="1.8" d="M14 3.5V9h5.5"/></svg>';
    }

    function toolsRenderList(ul, dir, data) {
      ul.innerHTML = '';
      (data.folders || []).forEach(function (folder) {
        var rel = toolsJoin(dir, folder.name);
        var li = document.createElement('li');
        li.setAttribute('data-tools-folder', rel);
        li.setAttribute('data-tools-name', folder.name);
        li.setAttribute('data-tools-has-media', folder.has_media ? '1' : '0');
        li.setAttribute('data-tools-has-folders', folder.has_folders ? '1' : '0');
        var row = document.createElement('button');
        row.type = 'button';
        row.className = 'tools-row is-folder';
        row.setAttribute('data-tools-expand', '');
        row.setAttribute('aria-expanded', 'false');
        row.innerHTML = '<span class="expand-caret" aria-hidden="true"></span>' + toolsFolderIcon()
          + '<span class="tools-name"></span>';
        row.querySelector('.tools-name').textContent = folder.name;
        var kids = document.createElement('ul');
        kids.hidden = true;
        li.appendChild(row);
        li.appendChild(kids);
        ul.appendChild(li);
      });
      (data.files || []).forEach(function (file) {
        var rel = toolsJoin(dir, file.name);
        var li = document.createElement('li');
        li.setAttribute('data-tools-file', rel);
        li.setAttribute('data-tools-name', file.name);
        li.setAttribute('data-tools-dir', dir || '');
        var row = document.createElement('div');
        row.className = 'tools-row is-file';
        row.innerHTML = '<span class="tools-caret-spacer" aria-hidden="true"></span>' + toolsFileIcon()
          + '<span class="tools-name"></span>';
        row.querySelector('.tools-name').textContent = file.name;
        li.appendChild(row);
        ul.appendChild(li);
      });
      if (!data.folders.length && !data.files.length) {
        var empty = document.createElement('li');
        empty.className = 'tools-row is-file';
        empty.textContent = 'Empty folder';
        ul.appendChild(empty);
      }
    }

    function toolsLoad(dir, ul, done) {
      if (!browseUrl || !toolsSource) return;
      var src = toolsSource.value;
      var url = browseUrl + (browseUrl.indexOf('?') === -1 ? '?' : '&')
        + 'src=' + encodeURIComponent(src) + '&dir=' + encodeURIComponent(dir || '');
      fetch(url, { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (!data || !data.ok) {
            toolsSetStatus((data && data.error) || 'Could not read that folder.');
            if (done) done(null);
            return;
          }
          toolsRenderList(ul, dir || '', data);
          if (ul) {
            ul.dataset.loaded = '1';
            ul.dataset.extensions = JSON.stringify(data.extensions || []);
            ul.dataset.files = JSON.stringify((data.files || []).map(function (f) { return f.name; }));
            if (ul.parentElement) toolsSetFlags(ul.parentElement, data);
          }
          if (done) done(data);
        })
        .catch(function () {
          toolsSetStatus('Could not read that folder.');
          if (done) done(null);
        });
    }

    function toolsKids(li) {
      if (!li) return null;
      for (var i = 0; i < li.children.length; i++) {
        if (li.children[i].tagName === 'UL') return li.children[i];
      }
      return null;
    }

    function toolsLoadRoot() {
      if (!toolsTree || !toolsSource || !toolsSource.value) {
        if (toolsTree) toolsTree.innerHTML = '';
        return;
      }
      if (toolsSource.selectedOptions[0] && toolsSource.selectedOptions[0].disabled) {
        toolsTree.innerHTML = '';
        return;
      }
      toolsTree.innerHTML = '';
      var li = document.createElement('li');
      li.setAttribute('data-tools-folder', '');
      li.setAttribute('data-tools-name', toolsSource.options[toolsSource.selectedIndex].text);
      var row = document.createElement('button');
      row.type = 'button';
      row.className = 'tools-row is-folder';
      row.setAttribute('data-tools-expand', '');
      row.setAttribute('aria-expanded', 'true');
      row.innerHTML = '<span class="expand-caret" aria-hidden="true"></span>' + toolsFolderIcon()
        + '<span class="tools-name"></span>';
      row.querySelector('.tools-name').textContent = toolsSource.options[toolsSource.selectedIndex].text;
      var kids = document.createElement('ul');
      li.appendChild(row);
      li.appendChild(kids);
      toolsTree.appendChild(li);
      toolsLoad('', kids, function (data) {
        toolsSetFlags(li, data);
        if (data) toolsSetStatus('Right-click a file for Trash, a folder of files for Rename Group, or a folder of folders for Smart Rename.');
      });
    }

    var toolsPicker = toolsPage.querySelector('[data-tools-source-picker]');
    var toolsSourceButton = toolsPicker ? toolsPicker.querySelector('[data-tools-source-button]') : null;
    var toolsSourceList = toolsPicker ? toolsPicker.querySelector('[data-tools-source-list]') : null;

    function toolsSourceOption(id) {
      if (!toolsSourceList) return null;
      var items = toolsSourceList.querySelectorAll('[data-tools-source-option]');
      var i;
      for (i = 0; i < items.length; i++) {
        if (items[i].getAttribute('data-tools-source-option') === id) return items[i];
      }
      return null;
    }

    function toolsPaintSourceButton() {
      if (!toolsSourceButton || !toolsSource) return;
      var option = toolsSourceOption(toolsSource.value);
      var items = toolsSourceList ? toolsSourceList.querySelectorAll('[data-tools-source-option]') : [];
      var i;
      toolsSourceButton.textContent = '';
      if (option) {
        for (i = 0; i < option.childNodes.length; i++) {
          toolsSourceButton.appendChild(option.childNodes[i].cloneNode(true));
        }
      }
      for (i = 0; i < items.length; i++) {
        items[i].setAttribute('aria-selected', items[i] === option ? 'true' : 'false');
      }
    }

    function toolsSourceOpen(open) {
      if (!toolsSourceList || !toolsSourceButton) return;
      toolsSourceList.hidden = !open;
      toolsSourceButton.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    if (toolsSourceButton && toolsSourceList && toolsSource) {
      toolsPaintSourceButton();
      toolsSourceButton.addEventListener('click', function () {
        toolsSourceOpen(toolsSourceList.hidden);
      });
      toolsSourceList.addEventListener('click', function (event) {
        var option = event.target.closest('[data-tools-source-option]');
        if (!option || !toolsSourceList.contains(option)) return;
        if (option.getAttribute('aria-disabled') === 'true') return;
        var id = option.getAttribute('data-tools-source-option') || '';
        toolsSourceOpen(false);
        if (!id || toolsSource.value === id) return;
        toolsSource.value = id;
        toolsPaintSourceButton();
        var change = document.createEvent('HTMLEvents');
        change.initEvent('change', true, false);
        toolsSource.dispatchEvent(change);
      });
      document.addEventListener('click', function (event) {
        if (toolsSourceList.hidden || !toolsPicker || toolsPicker.contains(event.target)) return;
        toolsSourceOpen(false);
      });
      document.addEventListener('keydown', function (event) {
        if (toolsSourceList.hidden) return;
        if (event.key !== 'Escape' && event.keyCode !== 27) return;
        event.preventDefault();
        toolsSourceOpen(false);
        if (toolsSourceButton.focus) toolsSourceButton.focus();
      });
    }

    if (toolsSource) {
      toolsSource.addEventListener('change', function () {
        toolsCloseMenu();
        toolsLoadRoot();
      });
      toolsLoadRoot();
    }

    if (toolsTree) {
      toolsTree.addEventListener('click', function (event) {
        var exp = event.target.closest('[data-tools-expand]');
        if (!exp || menuFromPress) {
          menuFromPress = false;
          return;
        }
        var li = exp.closest('[data-tools-folder]');
        if (!li) return;
        var kids = toolsKids(li);
        if (!kids) return;
        var open = exp.getAttribute('aria-expanded') === 'true';
        if (open) {
          exp.setAttribute('aria-expanded', 'false');
          kids.hidden = true;
          return;
        }
        exp.setAttribute('aria-expanded', 'true');
        kids.hidden = false;
        if (kids.dataset.loaded !== '1') {
          toolsLoad(li.getAttribute('data-tools-folder') || '', kids);
        }
      });

      function toolsTargetFromEvent(event) {
        var row = event.target.closest('.tools-row');
        if (!row) return null;
        if (row.classList.contains('is-folder')) return row.closest('[data-tools-folder]');
        if (row.classList.contains('is-file')) return row.closest('[data-tools-file]');
        return null;
      }

      var clearingToolsSelection = false;

      function clearToolsSelection() {
        if (clearingToolsSelection || !window.getSelection) return;
        var sel = window.getSelection();
        if (!sel || !sel.anchorNode) return;
        var node = sel.anchorNode;
        var el = node.nodeType === 1 ? node : node.parentNode;
        if (!el || !toolsTree.contains(el)) return;
        clearingToolsSelection = true;
        try {
          if (sel.removeAllRanges) sel.removeAllRanges();
          else if (sel.empty) sel.empty();
        } finally {
          clearingToolsSelection = false;
        }
      }

      toolsTree.addEventListener('selectstart', function (event) {
        event.preventDefault();
      });
      document.addEventListener('selectionchange', clearToolsSelection);
      toolsTree.addEventListener('contextmenu', function (event) {
        var target = toolsTargetFromEvent(event);
        if (!target) return;
        event.preventDefault();
        clearToolsSelection();
        toolsOpenMenu(event.clientX, event.clientY, target);
      });
      toolsTree.addEventListener('touchstart', function (event) {
        var folder = toolsTargetFromEvent(event);
        if (!folder || !event.touches || !event.touches[0]) return;
        var touch = event.touches[0];
        menuFromPress = false;
        clearToolsSelection();
        menuTimer = window.setTimeout(function () {
          menuFromPress = true;
          clearToolsSelection();
          toolsOpenMenu(touch.clientX, touch.clientY, folder);
        }, 520);
      }, { passive: true });
      toolsTree.addEventListener('touchend', function (event) {
        window.clearTimeout(menuTimer);
        clearToolsSelection();
        if (menuFromPress) event.preventDefault();
      });
      toolsTree.addEventListener('touchmove', function () {
        window.clearTimeout(menuTimer);
        clearToolsSelection();
      }, { passive: true });
      toolsTree.addEventListener('touchcancel', function () {
        window.clearTimeout(menuTimer);
        clearToolsSelection();
      });
    }

    document.addEventListener('click', function (event) {
      if (!toolsMenu || toolsMenu.hidden) return;
      if (toolsMenu.contains(event.target)) return;
      toolsCloseMenu();
    });

    function toolsSuggestFind(names) {
      if (!names || !names.length) return '';
      var prefix = String(names[0] || '');
      for (var i = 1; i < names.length; i++) {
        var s = String(names[i] || '');
        var n = Math.min(prefix.length, s.length);
        var j = 0;
        while (j < n && prefix.charAt(j) === s.charAt(j)) j += 1;
        prefix = prefix.slice(0, j);
        if (!prefix) return '';
      }
      return prefix;
    }

    function toolsApplyFindSuggest(findEl, names) {
      if (!findEl) return;
      var suggest = toolsSuggestFind(names);
      findEl.setAttribute('data-rename-suggest', suggest);
      findEl.placeholder = suggest || 'Text shared by the filenames';
      findEl.value = suggest;
    }

    function toolsFillExts(exts) {
      var wrap = document.querySelector('[data-rename-exts]');
      if (!wrap) return;
      wrap.innerHTML = '';
      if (!exts || !exts.length) {
        wrap.innerHTML = '<p class="hint">No files with extensions in this folder.</p>';
        return;
      }
      exts.forEach(function (ext) {
        var safe = String(ext).replace(/[^a-z0-9]+/gi, '');
        if (!safe) return;
        var label = document.createElement('label');
        label.className = 'grok-toggle';
        var box = document.createElement('input');
        box.type = 'checkbox';
        box.checked = true;
        box.setAttribute('data-rename-ext', safe);
        var span = document.createElement('span');
        span.textContent = '.' + safe;
        label.appendChild(box);
        label.appendChild(span);
        wrap.appendChild(label);
      });
    }

    var renameBtn = document.querySelector('[data-tools-rename]');
    if (renameBtn) {
      renameBtn.addEventListener('click', function (event) {
        event.preventDefault();
        toolsCloseMenu();
        if (!menuTarget) return;
        var dir = menuTarget.getAttribute('data-tools-folder') || '';
        var name = menuTarget.getAttribute('data-tools-name') || dir || 'this folder';
        var kids = toolsKids(menuTarget);
        var exts = [];
        try {
          exts = JSON.parse((kids && kids.dataset.extensions) || '[]');
        } catch (e) {}
        var folderHint = document.querySelector('[data-rename-folder]');
        if (folderHint) folderHint.textContent = name;
        var find = document.querySelector('[data-rename-find]');
        var replace = document.querySelector('[data-rename-replace]');
        if (replace) replace.value = '';
        var err = document.querySelector('[data-rename-error]');
        var ok = document.querySelector('[data-rename-ok]');
        var log = document.querySelector('[data-rename-log]');
        if (err) { err.hidden = true; err.textContent = ''; }
        if (ok) { ok.hidden = true; ok.textContent = ''; }
        if (log) { log.hidden = true; log.innerHTML = ''; }
        toolsRenameStageReset();
        var fill = function (list, files) {
          toolsFillExts(list || []);
          var names = [];
          if (files && files.length) {
            names = files.map(function (f) { return typeof f === 'string' ? f : f.name; });
          } else if (kids) {
            try { names = JSON.parse(kids.dataset.files || '[]'); } catch (e) {}
          }
          toolsApplyFindSuggest(find, names);
          overlayOpen('rename-group');
          if (find) find.focus();
        };
        if (kids && kids.dataset.loaded === '1') {
          fill(exts);
          return;
        }
        toolsLoad(dir, kids, function (data) {
          if (kids) {
            kids.hidden = false;
            var exp = menuTarget.querySelector('[data-tools-expand]');
            if (exp) exp.setAttribute('aria-expanded', 'true');
          }
          fill(data ? data.extensions : [], data ? data.files : []);
        });
      });
    }

    var renameRun = document.querySelector('[data-rename-run]');
    var renameStaged = false;
    var renameFinished = false;

    function toolsRenameStageReset() {
      renameStaged = false;
      renameFinished = false;
      if (renameRun) {
        renameRun.hidden = false;
        renameRun.disabled = false;
        renameRun.textContent = 'Rename';
      }
      var log = document.querySelector('[data-rename-log]');
      if (log) {
        log.style.minHeight = '';
        log.style.maxHeight = '';
      }
    }

    function toolsRenameFinish() {
      var log = document.querySelector('[data-rename-log]');
      var extra = 0;
      var buttonStyle;
      var grown;
      if (renameRun && !renameRun.hidden) {
        buttonStyle = window.getComputedStyle(renameRun);
        extra = renameRun.offsetHeight;
        extra += parseFloat(buttonStyle.marginTop) || 0;
        extra += parseFloat(buttonStyle.marginBottom) || 0;
      }
      renameStaged = false;
      renameFinished = true;
      if (renameRun) renameRun.hidden = true;
      if (log && !log.hidden && extra > 0) {
        grown = log.offsetHeight + extra;
        log.style.maxHeight = grown + 'px';
        log.style.minHeight = grown + 'px';
      }
    }

    function toolsPaintRenameLog(log, changes) {
      if (!log) return;
      log.innerHTML = '';
      var rows = changes || [];
      var i;
      var row;
      var li;
      for (i = 0; i < rows.length; i++) {
        row = rows[i];
        li = document.createElement('li');
        if (!row.ok) li.className = 'is-error';
        li.textContent = row.from + ' → ' + row.to + (row.ok ? '' : ' (' + (row.error || 'failed') + ')');
        log.appendChild(li);
      }
      log.hidden = rows.length === 0;
    }

    function toolsRenameDropPreview() {
      if (!renameStaged && !renameFinished) return;
      toolsRenameStageReset();
      var log = document.querySelector('[data-rename-log]');
      var ok = document.querySelector('[data-rename-ok]');
      if (log) { log.hidden = true; log.innerHTML = ''; }
      if (ok) { ok.hidden = true; ok.textContent = ''; }
    }

    if (renameRun) {
      var renameFindEl = document.querySelector('[data-rename-find]');
      var renameReplaceEl = document.querySelector('[data-rename-replace]');
      var renameExts = document.querySelector('[data-rename-exts]');
      if (renameFindEl) renameFindEl.addEventListener('input', toolsRenameDropPreview);
      if (renameReplaceEl) renameReplaceEl.addEventListener('input', toolsRenameDropPreview);
      if (renameExts) renameExts.addEventListener('change', toolsRenameDropPreview);
      renameRun.addEventListener('click', function () {
        if (!renameUrl || !toolsSource || !menuTarget) return;
        var findEl = document.querySelector('[data-rename-find]');
        var replaceEl = document.querySelector('[data-rename-replace]');
        var err = document.querySelector('[data-rename-error]');
        var ok = document.querySelector('[data-rename-ok]');
        var log = document.querySelector('[data-rename-log]');
        var find = findEl ? findEl.value : '';
        if (!find && findEl) {
          find = (findEl.getAttribute('data-rename-suggest') || findEl.placeholder || '').trim();
        }
        if (!find || find === 'Text shared by the filenames') {
          if (err) { err.hidden = false; err.textContent = 'Enter the text to find in filenames.'; }
          return;
        }
        var exts = [];
        document.querySelectorAll('[data-rename-ext]').forEach(function (box) {
          if (box.checked) exts.push(box.getAttribute('data-rename-ext'));
        });
        if (!exts.length) {
          if (err) { err.hidden = false; err.textContent = 'Choose at least one file type.'; }
          return;
        }
        var preview = !renameStaged;
        renameRun.disabled = true;
        fetch(renameUrl, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          credentials: 'same-origin',
          body: JSON.stringify({
            src: toolsSource.value,
            dir: menuTarget.getAttribute('data-tools-folder') || '',
            find: find,
            replace: replaceEl ? replaceEl.value : '',
            extensions: exts,
            preview: preview ? 1 : 0
          })
        }).then(function (r) { return r.json(); }).then(function (data) {
          renameRun.disabled = false;
          if (!data || !data.ok) {
            if (err) { err.hidden = false; err.textContent = (data && data.error) || 'Rename failed.'; }
            if (ok) ok.hidden = true;
            return;
          }
          if (err) { err.hidden = true; err.textContent = ''; }
          toolsPaintRenameLog(log, data.changes || []);
          if (data.preview) {
            var planned = data.planned || 0;
            if (!data.changes || !data.changes.length) {
              if (err) { err.hidden = false; err.textContent = 'No filenames contain that text.'; }
              if (ok) ok.hidden = true;
              toolsRenameStageReset();
              return;
            }
            if (ok) {
              ok.hidden = false;
              ok.textContent = planned
                ? ('Preview of ' + planned + ' rename' + (planned === 1 ? '' : 's') + '. Press Apply to rename.')
                : 'Nothing will be renamed.';
            }
            if (planned) {
              renameStaged = true;
              renameRun.textContent = 'Apply';
            } else {
              toolsRenameStageReset();
            }
            return;
          }
          if (ok) {
            ok.hidden = false;
            ok.textContent = 'Renamed ' + (data.renamed || 0)
              + (data.catalog ? ', catalog updated ' + data.catalog : '')
              + (data.skipped ? ', skipped ' + data.skipped : '')
              + (data.errors ? ', errors ' + data.errors : '') + '.';
          }
          if (data.errors) {
            renameStaged = true;
            renameRun.textContent = 'Apply';
          } else {
            toolsRenameFinish();
          }
          var kids = toolsKids(menuTarget);
          if (kids) toolsLoad(menuTarget.getAttribute('data-tools-folder') || '', kids);
        }).catch(function () {
          renameRun.disabled = false;
          if (err) { err.hidden = false; err.textContent = 'Rename failed.'; }
        });
      });
    }

    var deleteBtn = document.querySelector('[data-tools-delete]');
    if (deleteBtn) {
      deleteBtn.addEventListener('click', function (event) {
        event.preventDefault();
        toolsCloseMenu();
        if (!menuTarget || !menuTarget.hasAttribute('data-tools-file') || !deleteUrl || !toolsSource) return;
        var rel = menuTarget.getAttribute('data-tools-file') || '';
        var name = menuTarget.getAttribute('data-tools-name') || rel || 'this file';
        var parentDir = menuTarget.getAttribute('data-tools-dir') || '';
        var parentList = menuTarget.parentElement;
        if (!window.confirm('Trash “' + name + '”?')) return;
        toolsSetStatus('Trashing “' + name + '”…');
        fetch(deleteUrl, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          credentials: 'same-origin',
          body: JSON.stringify({
            src: toolsSource.value,
            file: rel
          })
        }).then(function (r) { return r.json(); }).then(function (data) {
          if (!data || !data.ok) {
            var reason = data && data.error ? String(data.error) : '';
            var line = 'Trash “' + name + '” did not run.';
            if (reason) line += ' ' + reason;
            toolsSetStatus(line, 'error');
            return;
          }
          toolsSetStatus('Trashed “' + name + '”.');
          if (parentList && parentList.tagName === 'UL') {
            toolsLoad(parentDir, parentList);
          }
        }).catch(function () {
          toolsSetStatus('Trash “' + name + '” did not run.', 'error');
        });
      });
    }

    function smartPlanLine(plan) {
      var label = plan.label || 'Folder';
      if (plan.skip) {
        return label + ': no change';
      }
      return label + ':  \'' + (plan.sample || '') + '\' -> \'' + (plan.preview || '') + '\'';
    }

    var smartRenameBtn = document.querySelector('[data-tools-smart-rename]');
    var smartPlanRun = document.querySelector('[data-smart-plan-run]');
    if (smartRenameBtn) {
      smartRenameBtn.addEventListener('click', function (event) {
        event.preventDefault();
        toolsCloseMenu();
        if (!menuTarget || !smartPlanUrl || !toolsSource) return;
        smartPlans = [];
        var status = document.querySelector('[data-smart-plan-status]');
        var err = document.querySelector('[data-smart-plan-error]');
        var list = document.querySelector('[data-smart-plan-list]');
        var actions = document.querySelector('[data-smart-plan-actions]');
        if (status) status.textContent = 'Asking Grok to plan renames…';
        if (err) { err.hidden = true; err.textContent = ''; }
        if (list) { list.hidden = true; list.innerHTML = ''; }
        if (actions) actions.hidden = true;
        if (smartPlanRun) smartPlanRun.disabled = true;
        overlayOpen('smart-rename-plan');
        fetch(smartPlanUrl, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          credentials: 'same-origin',
          body: JSON.stringify({
            src: toolsSource.value,
            dir: menuTarget.getAttribute('data-tools-folder') || ''
          })
        }).then(function (r) { return r.json(); }).then(function (data) {
          if (!data || !data.ok) {
            if (status) status.textContent = '';
            if (err) {
              err.hidden = false;
              err.textContent = (data && data.error) || 'Could not plan Smart Rename.';
            }
            return;
          }
          smartPlans = data.plans || [];
          if (status) {
            status.textContent = smartPlans.length
              ? 'Review the planned renames, then tap Rename.'
              : 'Grok did not return any plans.';
          }
          if (list) {
            list.innerHTML = '';
            smartPlans.forEach(function (plan) {
              var li = document.createElement('li');
              if (plan.skip) li.className = 'is-skip';
              li.textContent = smartPlanLine(plan);
              list.appendChild(li);
            });
            list.hidden = smartPlans.length === 0;
          }
          var runnable = smartPlans.some(function (plan) { return plan.find && !plan.skip; });
          if (actions) actions.hidden = !runnable;
          if (smartPlanRun) smartPlanRun.disabled = !runnable;
        }).catch(function () {
          if (status) status.textContent = '';
          if (err) { err.hidden = false; err.textContent = 'Could not plan Smart Rename.'; }
        });
      });
    }

    if (smartPlanRun) {
      smartPlanRun.addEventListener('click', function () {
        if (!smartRunUrl || !toolsSource) return;
        var runnable = smartPlans.filter(function (plan) { return plan.find && !plan.skip; });
        if (!runnable.length) return;
        smartPlanRun.disabled = true;
        fetch(smartRunUrl, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          credentials: 'same-origin',
          body: JSON.stringify({
            src: toolsSource.value,
            plans: runnable
          })
        }).then(function (r) { return r.json(); }).then(function (data) {
          smartPlanRun.disabled = false;
          overlayClose(document.querySelector('[data-overlay="smart-rename-plan"]'));
          var summary = document.querySelector('[data-smart-result-summary]');
          var list = document.querySelector('[data-smart-result-list]');
          if (!data || !data.ok) {
            if (summary) {
              summary.className = 'form-banner is-error';
              summary.textContent = (data && data.error) || 'Smart Rename failed.';
            }
            if (list) list.innerHTML = '';
            overlayOpen('smart-rename-result');
            return;
          }
          if (summary) {
            summary.className = 'form-banner is-ok';
            summary.textContent = 'Renamed ' + (data.renamed || 0)
              + (data.catalog ? ', catalog updated ' + data.catalog : '')
              + (data.skipped ? ', skipped ' + data.skipped : '')
              + (data.errors ? ', errors ' + data.errors : '') + '.';
          }
          if (list) {
            list.innerHTML = '';
            (data.folders || []).forEach(function (folder) {
              var head = document.createElement('li');
              head.textContent = (folder.label || 'Folder') + ': '
                + (folder.renamed || 0) + ' renamed'
                + (folder.skipped ? ', ' + folder.skipped + ' skipped' : '')
                + (folder.errors ? ', ' + folder.errors + ' errors' : '');
              list.appendChild(head);
              (folder.changes || []).forEach(function (row) {
                var li = document.createElement('li');
                if (!row.ok) li.className = 'is-skip';
                li.textContent = row.from + ' → ' + row.to + (row.ok ? '' : ' (' + (row.error || 'failed') + ')');
                list.appendChild(li);
              });
            });
          }
          overlayOpen('smart-rename-result');
          if (menuTarget) {
            var kids = toolsKids(menuTarget);
            if (kids) toolsLoad(menuTarget.getAttribute('data-tools-folder') || '', kids);
          }
        }).catch(function () {
          smartPlanRun.disabled = false;
          overlayClose(document.querySelector('[data-overlay="smart-rename-plan"]'));
          var summary = document.querySelector('[data-smart-result-summary]');
          if (summary) {
            summary.className = 'form-banner is-error';
            summary.textContent = 'Smart Rename failed.';
          }
          overlayOpen('smart-rename-result');
        });
      });
    }
  }

  var refreshBusy = false;

  function refreshButtonLabel(button) {
    if (!button.getAttribute('data-refresh-label')) {
      button.setAttribute('data-refresh-label', button.textContent);
    }
    return button.getAttribute('data-refresh-label') || 'Refresh Source Folders';
  }

  function refreshMarkBusy(button) {
    button.classList.add('is-busy', 'is-refreshing');
    button.setAttribute('aria-busy', 'true');
    refreshButtonLabel(button);
    button.textContent = '';
    var spin = document.createElement('span');
    spin.className = 'refresh-spin';
    spin.setAttribute('aria-hidden', 'true');
    var label = document.createElement('span');
    label.textContent = 'Refreshing source folders\u2026';
    button.appendChild(spin);
    button.appendChild(label);
  }

  function refreshReset() {
    refreshBusy = false;
    document.querySelectorAll('[data-refresh-sources]').forEach(function (button) {
      button.classList.remove('is-busy', 'is-refreshing');
      button.removeAttribute('aria-busy');
      button.disabled = false;
      button.textContent = refreshButtonLabel(button);
    });
    document.querySelectorAll('[data-refresh-status]').forEach(function (status) {
      status.hidden = true;
    });
    var save = document.querySelector('.config-form button[type="submit"]');
    if (save) {
      save.classList.remove('is-busy');
      save.disabled = false;
    }
  }

  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || !form.id || form.id.indexOf('refresh-sources-') !== 0) {
      if (refreshBusy) event.preventDefault();
      return;
    }
    if (refreshBusy) {
      event.preventDefault();
      return;
    }
    refreshBusy = true;
    document.querySelectorAll('[data-refresh-sources]').forEach(function (button) {
      if (button.getAttribute('form') === form.id) {
        refreshMarkBusy(button);
        return;
      }
      button.classList.add('is-busy');
      button.disabled = true;
    });
    var catalog = form.id === 'refresh-sources-music' ? 'music' : 'video';
    var status = document.querySelector('[data-refresh-status="' + catalog + '"]');
    if (status) status.hidden = false;
    var save = document.querySelector('.config-form button[type="submit"]');
    if (save) {
      save.classList.add('is-busy');
      save.disabled = true;
    }
  });

  window.addEventListener('pageshow', function (event) {
    if (event.persisted) refreshReset();
  });

  var smartRoot = document.querySelector('[data-smart-search]');
  if (smartRoot && smartRoot.getAttribute('data-configured') === '1') {
    var smartLog = smartRoot.querySelector('[data-smart-log]');
    var smartCost = smartRoot.querySelector('[data-smart-cost]');
    var smartError = smartRoot.querySelector('[data-smart-error]');
    var smartRetryWrap = smartRoot.querySelector('[data-smart-retry-wrap]');
    var smartForm = smartRoot.querySelector('[data-smart-form]');
    var smartInput = smartRoot.querySelector('[data-smart-input]');
    var smartSend = smartRoot.querySelector('[data-smart-send]');
    var smartTimer = 0;
    var smartSignature = '';
    var smartState = { messages: [], status: 'idle' };

    function smartText(value) {
      return (value == null ? '' : String(value));
    }

    function smartInitial(title) {
      var text = smartText(title).replace(/^\s+/, '');
      return text ? text.charAt(0).toUpperCase() : '?';
    }

    function smartReadState() {
      var node = document.getElementById('smart-search-state');
      if (!node) return;
      try {
        var parsed = JSON.parse(node.textContent || '');
        if (parsed && typeof parsed === 'object') smartApply(parsed, false);
      } catch (err) {}
    }

    function smartApply(data, scroll) {
      if (!data || typeof data !== 'object') return;
      smartState = data;
      if (smartCost) {
        smartCost.textContent = 'This turn ' + (data.turn_cost || '$0.0000') + ' · Chat ' + (data.total_cost || '$0.0000');
      }
      if (smartError) {
        var err = smartText(data.error);
        smartError.hidden = err === '';
        smartError.textContent = err;
      }
      if (smartRetryWrap) smartRetryWrap.hidden = data.status !== 'error';
      var clearing = data.status === 'discard' || data.pending_discard;
      var running = data.status === 'running' || clearing;
      if (smartInput) smartInput.disabled = !!running;
      if (smartSend) smartSend.disabled = !!running;
      var signature = [
        data.status || '',
        data.progress || '',
        (data.messages && data.messages.length) || 0,
        data.error || '',
        data.turn_cost || '',
        data.total_cost || '',
        clearing ? '1' : '0'
      ].join('\n');
      if (signature !== smartSignature) {
        smartSignature = signature;
        smartRender(data);
        if (scroll) {
          window.scrollTo(0, Math.max(document.body.scrollHeight, document.documentElement.scrollHeight));
        }
      }
      if (smartTimer) {
        window.clearTimeout(smartTimer);
        smartTimer = 0;
      }
      if (running) {
        smartTimer = window.setTimeout(function () { smartContinue(); }, 700);
      }
    }

    var smartHitOpen = {};
    var smartHitKeys = '';
    var smartHitsSeq = 0;

    function smartHitsKey(index, msg) {
      var results = msg && msg.results ? msg.results : [];
      var parts = [String(index), String(results.length)];
      var titleLimit = results.length < 3 ? results.length : 3;
      for (var i = 0; i < titleLimit; i++) {
        parts.push(smartText(results[i] && results[i].title).replace(/[\r\n\u001f]/g, ' '));
      }
      parts.push(smartText(msg && msg.body).replace(/[\r\n\u001f]/g, ' ').slice(0, 48));
      return parts.join('\u001f');
    }

    function smartHitsSummary(results) {
      var count = results.length;
      var label = count === 1 ? '1 title' : (count + ' titles');
      var names = [];
      var nameLimit = count < 4 ? count : 4;
      for (var i = 0; i < nameLimit; i++) {
        var title = smartText(results[i] && results[i].title).replace(/\s+/g, ' ').replace(/^\s+|\s+$/g, '');
        if (title) names.push(title);
      }
      if (!names.length) return label;
      return label + ' \u00b7 ' + names.join(', ');
    }

    function smartRender(data) {
      if (!smartLog) return;
      while (smartLog.firstChild) smartLog.removeChild(smartLog.firstChild);
      smartHitsSeq = 0;
      var messages = data.messages || [];
      if (!messages.length && data.status !== 'running') {
        var hint = document.createElement('p');
        hint.className = 'smart-search-hint';
        hint.textContent = 'Ask about titles already matched with TMDB. This does not look up new titles. For example: sci-fi from the 80s with time travel. A follow-up narrows these results.';
        smartLog.appendChild(hint);
      }
      var plan = [];
      var resultIndex = 0;
      for (var i = 0; i < messages.length; i++) {
        var msg = messages[i];
        var results = msg && msg.role === 'assistant' && msg.results ? msg.results : [];
        if (msg && msg.role === 'assistant' && results.length) {
          plan.push({ msg: msg, key: smartHitsKey(resultIndex, msg) });
          resultIndex += 1;
        } else {
          plan.push({ msg: msg, key: '' });
        }
      }
      var keys = [];
      for (var k = 0; k < plan.length; k++) {
        if (plan[k].key) keys.push(plan[k].key);
      }
      var joined = keys.join('\n');
      var sameSets = joined !== '' && joined === smartHitKeys;
      smartHitKeys = joined;
      var lastKey = keys.length ? keys[keys.length - 1] : '';
      for (var n = 0; n < plan.length; n++) {
        var item = plan[n];
        var open = false;
        if (item.key) {
          if (!sameSets) {
            open = item.key === lastKey;
          } else if (Object.prototype.hasOwnProperty.call(smartHitOpen, item.key)) {
            open = !!smartHitOpen[item.key];
          } else {
            open = item.key === lastKey;
          }
          smartHitOpen[item.key] = open;
        }
        smartRenderMessage(item.msg, item.key, open);
      }
      var clearing = data.status === 'discard' || data.pending_discard;
      if ((data.status === 'running' || clearing) && (data.progress || clearing)) {
        var progress = document.createElement('p');
        progress.className = 'smart-search-progress';
        progress.setAttribute('role', 'status');
        progress.textContent = smartText(data.progress) || 'Clearing the search…';
        smartLog.appendChild(progress);
      }
    }

    function smartRenderMessage(msg, hitKey, hitOpen) {
      var role = msg && msg.role === 'assistant' ? 'assistant' : 'user';
      var block = document.createElement('article');
      block.className = 'smart-msg smart-msg-' + role;
      var body = document.createElement('p');
      body.className = 'smart-msg-body';
      body.textContent = smartText(msg && msg.body);
      block.appendChild(body);
      var results = msg && msg.results ? msg.results : [];
      if (role === 'assistant' && results.length) {
        var wrap = document.createElement('div');
        wrap.className = 'smart-hits';
        wrap.setAttribute('data-smart-hits', '');
        wrap.setAttribute('data-smart-hits-key', hitKey || '');
        var listId = 'smart-hits-list-' + String(smartHitsSeq);
        smartHitsSeq += 1;
        var toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'smart-hits-toggle';
        toggle.setAttribute('data-smart-hits-toggle', '');
        toggle.setAttribute('aria-expanded', hitOpen ? 'true' : 'false');
        toggle.setAttribute('aria-controls', listId);
        var caret = document.createElement('span');
        caret.className = 'expand-caret';
        caret.setAttribute('aria-hidden', 'true');
        var summary = document.createElement('span');
        summary.className = 'smart-hits-summary';
        summary.textContent = smartHitsSummary(results);
        toggle.appendChild(caret);
        toggle.appendChild(summary);
        var list = document.createElement('div');
        list.className = 'smart-hits-list';
        list.id = listId;
        list.setAttribute('data-smart-hits-list', '');
        if (!hitOpen) list.hidden = true;
        for (var i = 0; i < results.length; i++) list.appendChild(smartHit(results[i]));
        wrap.appendChild(toggle);
        wrap.appendChild(list);
        block.appendChild(wrap);
      }
      smartLog.appendChild(block);
    }

    function smartHit(card) {
      var row = document.createElement('article');
      row.className = 'smart-hit';
      var thumb;
      if (card.href) {
        thumb = document.createElement('a');
        thumb.href = card.href;
      } else {
        thumb = document.createElement('div');
      }
      thumb.className = 'smart-hit-thumb';
      if (card.poster) {
        var img = document.createElement('img');
        img.src = card.poster;
        img.alt = '';
        img.width = 50;
        img.height = 75;
        thumb.appendChild(img);
      } else {
        var fallback = document.createElement('span');
        fallback.className = 'smart-hit-fallback';
        fallback.textContent = smartInitial(card.title);
        thumb.appendChild(fallback);
      }
      row.appendChild(thumb);
      var copy = document.createElement('div');
      copy.className = 'smart-hit-copy';
      var title = document.createElement(card.href ? 'a' : 'span');
      title.className = 'smart-hit-title';
      if (card.href) title.href = card.href;
      title.textContent = smartText(card.title) || 'Untitled';
      copy.appendChild(title);
      var meta = document.createElement('p');
      meta.className = 'smart-hit-meta';
      meta.textContent = card.year ? smartText(card.year) : 'Year unknown';
      copy.appendChild(meta);
      if (card.overview) {
        var overview = document.createElement('p');
        overview.className = 'smart-hit-overview';
        overview.textContent = smartText(card.overview);
        copy.appendChild(overview);
      }
      var smartEngines = playEngineIds(smartRoot);
      var smartCanPlay = false;
      var spi;
      for (spi = 0; spi < smartEngines.length; spi++) {
        if (playEngineAllowed(smartRoot, smartEngines[spi])) smartCanPlay = true;
      }
      if (smartCanPlay && card.play_id) {
        var scope = document.createElement('div');
        scope.setAttribute('data-kodi-scope', '');
        var play = document.createElement('button');
        play.type = 'button';
        play.className = 'btn btn-ghost catalog-play-compact smart-hit-play';
        play.setAttribute('data-play-control', '');
        play.textContent = 'Play';
        playCopyEngines(smartRoot, play, card.play_id);
        if (smartRoot.getAttribute('data-kodi') === '1') {
          play.setAttribute('data-kodi-play', '');
          play.setAttribute('data-kodi-id', card.play_id);
          play.setAttribute('data-kodi-url', smartRoot.getAttribute('data-play-url-kodi') || smartRoot.getAttribute('data-kodi-url') || '');
        }
        var status = document.createElement('p');
        status.className = 'form-banner smart-hit-status';
        status.setAttribute('data-kodi-status', '');
        status.hidden = true;
        status.setAttribute('role', 'status');
        scope.appendChild(play);
        scope.appendChild(status);
        copy.appendChild(scope);
      }
      row.appendChild(copy);
      return row;
    }

    function smartContinue() {
      smartPost('continue').then(function (data) {
        smartApply(data, true);
      }).catch(function () {
        if (smartError) {
          smartError.hidden = false;
          smartError.textContent = 'Could not reach Smart Search.';
        }
        smartTimer = window.setTimeout(function () { smartContinue(); }, 1500);
      });
    }

    function smartPost(action, text) {
      var body = new FormData();
      body.append('action', action);
      if (text) body.append('text', text);
      return fetch(smartRoot.getAttribute('data-run-url') || '', {
        method: 'POST',
        body: body,
        credentials: 'same-origin',
        cache: 'no-store'
      }).then(function (res) { return res.json(); });
    }

    if (smartForm) {
      smartForm.addEventListener('submit', function (event) {
        event.preventDefault();
        if (!smartInput || smartInput.disabled) return;
        var text = smartText(smartInput.value).replace(/^\s+|\s+$/g, '');
        if (!text) return;
        smartInput.disabled = true;
        if (smartSend) smartSend.disabled = true;
        smartPost('send', text).then(function (data) {
          if (data && data.ok !== false) smartInput.value = '';
          smartApply(data, true);
        }).catch(function () {
          smartPost('continue').then(function (data) {
            if (data && data.status === 'running' && smartInput) smartInput.value = '';
            smartApply(data, true);
          }).catch(function () {
            if (smartInput) smartInput.disabled = false;
            if (smartSend) smartSend.disabled = false;
            if (smartError) {
              smartError.hidden = false;
              smartError.textContent = 'Could not reach Smart Search.';
            }
          });
        });
      });
    }

    if (smartInput) {
      smartInput.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter' || event.shiftKey) return;
        event.preventDefault();
        if (smartSend && !smartSend.disabled) smartSend.click();
      });
    }

    var smartNew = smartRoot.querySelector('[data-smart-new]');
    if (smartNew) {
      smartNew.addEventListener('click', function () {
        var messages = smartState.messages || [];
        if (messages.length && !window.confirm('Discard this search?')) return;
        smartPost('discard').then(function (data) {
          if (smartInput) smartInput.value = '';
          smartApply(data, false);
        }).catch(function () {
          if (smartError) {
            smartError.hidden = false;
            smartError.textContent = 'Could not discard this search.';
          }
        });
      });
    }

    var smartRetry = smartRoot.querySelector('[data-smart-retry]');
    if (smartRetry) {
      smartRetry.addEventListener('click', function () {
        smartPost('retry').then(function (data) { smartApply(data, true); }).catch(function () {
          if (smartError) {
            smartError.hidden = false;
            smartError.textContent = 'Could not reach Smart Search.';
          }
        });
      });
    }

    if (smartLog) {
      smartLog.addEventListener('click', function (event) {
        var toggle = event.target.closest('[data-smart-hits-toggle]');
        if (!toggle || !smartLog.contains(toggle)) return;
        var wrap = toggle.closest('[data-smart-hits]');
        if (!wrap) return;
        var list = wrap.querySelector('[data-smart-hits-list]');
        var open = toggle.getAttribute('aria-expanded') !== 'true';
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (list) list.hidden = !open;
        var key = wrap.getAttribute('data-smart-hits-key') || '';
        if (key) smartHitOpen[key] = open;
      });
    }

    smartReadState();
  }

  var grokKey = document.querySelector('[data-grok-key]');
  if (grokKey) {
    var grokInput = grokKey.querySelector('[data-grok-key-input]');
    var grokButton = grokKey.querySelector('[data-grok-test]');
    var grokStatus = grokKey.querySelector('[data-grok-key-status]');
    var grokTested = grokInput ? grokInput.value : '';

    function grokTrim(value) {
      return String(value == null ? '' : value).replace(/^\s+|\s+$/g, '');
    }

    function grokPaint(status, message) {
      if (status === 'valid' || status === 'invalid') grokKey.setAttribute('data-grok-status', status);
      else grokKey.removeAttribute('data-grok-status');
      if (!grokStatus) return;
      grokStatus.textContent = message || '';
      grokStatus.hidden = !message;
    }

    if (grokInput) {
      grokInput.addEventListener('input', function () {
        if (grokInput.value !== grokTested) grokPaint('', '');
      });
    }

    if (grokButton && grokInput) {
      grokButton.addEventListener('click', function () {
        if (grokButton.disabled) return;
        var sent = grokTrim(grokInput.value);
        grokButton.disabled = true;
        grokButton.classList.add('is-busy');
        grokButton.setAttribute('aria-busy', 'true');
        grokButton.textContent = 'Testing\u2026';
        var body = new FormData();
        body.append('xai_api_key', sent);
        fetch(grokKey.getAttribute('data-grok-test-url') || '', {
          method: 'POST',
          body: body,
          credentials: 'same-origin',
          cache: 'no-store'
        }).then(function (res) {
          return res.json();
        }).then(function (data) {
          if (grokTrim(grokInput.value) !== sent) return;
          var message = data && data.message ? String(data.message) : 'This key could not be tested.';
          if (data && data.valid) grokPaint('valid', message);
          else grokPaint('invalid', message);
          grokTested = grokInput.value;
        }).catch(function () {
          if (grokTrim(grokInput.value) !== sent) return;
          grokPaint('invalid', 'Could not reach the key test.');
          grokTested = grokInput.value;
        }).then(function () {
          grokButton.disabled = false;
          grokButton.classList.remove('is-busy');
          grokButton.removeAttribute('aria-busy');
          grokButton.textContent = 'Test';
        });
      });
    }
  }

  (function () {
    var pathEl = document.querySelector('[data-share-path]');
    var menu = document.querySelector('[data-share-menu]');
    var command = menu ? menu.querySelector('[data-share-copy]') : null;
    var toast = document.querySelector('[data-share-toast]');
    if (!pathEl || !menu || !command) return;

    var timer = 0;
    var moved = false;
    var pressX = 0;
    var pressY = 0;
    var suppressClick = false;
    var shareBusy = false;
    var shareFinderFormat = false;
    var shareOpenedByPress = false;
    var toastTimer = 0;
    var clearingSelection = false;

    function clearShareSelection() {
      if (clearingSelection || !window.getSelection) return;
      var sel = window.getSelection();
      if (!sel || !sel.anchorNode) return;
      var node = sel.anchorNode;
      var el = node.nodeType === 1 ? node : node.parentNode;
      if (!el || !pathEl.contains(el)) return;
      clearingSelection = true;
      try {
        if (sel.removeAllRanges) sel.removeAllRanges();
        else if (sel.empty) sel.empty();
      } finally {
        clearingSelection = false;
      }
    }

    function shareShow(text, failed) {
      if (!toast) return;
      toast.textContent = text || '';
      toast.classList.toggle('is-error', !!failed);
      toast.hidden = !text;
      if (toastTimer) window.clearTimeout(toastTimer);
      toastTimer = 0;
      if (!text) return;
      toastTimer = window.setTimeout(function () {
        toastTimer = 0;
        toast.hidden = true;
        toast.textContent = '';
        toast.classList.remove('is-error');
      }, 3200);
    }

    function closeMenu(restore) {
      if (menu.hidden) return;
      menu.hidden = true;
      pathEl.classList.remove('is-menu-target');
      pathEl.removeAttribute('aria-expanded');
      shareFinderFormat = false;
      shareOpenedByPress = false;
      if (restore && pathEl.focus) pathEl.focus();
    }

    function openMenu(x, y) {
      pathEl.classList.add('is-menu-target');
      pathEl.setAttribute('aria-expanded', 'true');
      menu.hidden = false;
      var pad = 8;
      var w = menu.offsetWidth;
      var h = menu.offsetHeight;
      var left = Math.min(Math.max(pad, x), window.innerWidth - w - pad);
      var top = Math.min(Math.max(pad, y), window.innerHeight - h - pad);
      menu.style.left = left + 'px';
      menu.style.top = top + 'px';
      suppressClick = true;
      window.setTimeout(function () { suppressClick = false; }, 700);
      if (command.focus) command.focus();
    }

    function clearTimer() {
      if (!timer) return;
      window.clearTimeout(timer);
      timer = 0;
    }

    function shareFinderPath(smbPath) {
      var match = String(smbPath || '').match(/^(smb:\/\/[^/]+)(\/.*)?$/i);
      if (!match) return smbPath;
      var parts = (match[2] || '').split('/');
      var encoded = [];
      var i;
      for (i = 0; i < parts.length; i++) {
        if (!parts[i]) continue;
        encoded.push(encodeURIComponent(parts[i]));
      }
      if (encoded.length > 1) encoded.pop();
      if (!encoded.length) return match[1] + '/';
      return match[1] + '/' + encoded.join('/') + '/';
    }

    function shareWriteClipboard(text, done) {
      function fallback() {
        var area = document.createElement('textarea');
        area.value = text;
        area.style.position = 'fixed';
        area.style.top = '0';
        area.style.left = '0';
        area.style.width = '2em';
        area.style.height = '2em';
        area.style.padding = '0';
        area.style.border = 'none';
        area.style.outline = 'none';
        area.style.boxShadow = 'none';
        area.style.background = 'transparent';
        area.style.fontSize = '16px';
        document.body.appendChild(area);
        var ok = false;
        try {
          area.focus();
          area.select();
          if (area.setSelectionRange) area.setSelectionRange(0, area.value.length);
          ok = document.execCommand('copy');
        } catch (err) {
          ok = false;
        }
        document.body.removeChild(area);
        done(!!ok);
      }
      if (navigator.clipboard && navigator.clipboard.writeText && window.isSecureContext) {
        navigator.clipboard.writeText(text).then(function () { done(true); }, fallback);
        return;
      }
      fallback();
    }

    function sharePost(outcome, done) {
      var url = pathEl.getAttribute('data-share-url') || '';
      var id = pathEl.getAttribute('data-share-path') || '';
      var body = new FormData();
      body.append('id', id);
      if (outcome) body.append('outcome', outcome);
      fetch(url, { method: 'POST', body: body, credentials: 'same-origin', cache: 'no-store' })
        .then(function (res) { return res.json(); })
        .then(function (data) { done(data || null); })
        .catch(function () { done(null); });
    }

    function shareFinish(copied) {
      sharePost(copied ? 'copied' : 'clipboard', function (data) {
        shareBusy = false;
        if (!copied) {
          shareShow((data && data.message) ? String(data.message) : 'The file-share path could not be copied.', true);
          return;
        }
        if (!data || data.ok) shareShow('Copied the file-share path.', false);
        else shareShow(data.message ? String(data.message) : 'No file-share path is configured for this source.', true);
      });
    }

    function shareRun(finderFormat) {
      if (shareBusy || !window.fetch || !window.FormData) {
        if (!shareBusy) shareShow('Could not copy the file-share path.', true);
        return;
      }
      var url = pathEl.getAttribute('data-share-url') || '';
      var id = pathEl.getAttribute('data-share-path') || '';
      if (!url || !id) {
        shareShow('Could not copy the file-share path.', true);
        return;
      }
      var shareValue = pathEl.getAttribute('data-share-value') || '';
      shareBusy = true;
      if (shareValue.toLowerCase().indexOf('smb://') === 0) {
        var copiedPath = finderFormat ? shareFinderPath(shareValue) : shareValue;
        shareWriteClipboard(copiedPath, shareFinish);
        return;
      }
      sharePost('', function (data) {
        shareBusy = false;
        shareShow((data && data.message) ? String(data.message) : 'Could not copy the file-share path.', true);
      });
    }

    pathEl.addEventListener('selectstart', function (event) {
      event.preventDefault();
    });
    document.addEventListener('selectionchange', clearShareSelection);

    pathEl.addEventListener('pointerdown', function (event) {
      if (event.button != null && event.button !== 0) return;
      moved = false;
      pressX = event.clientX;
      pressY = event.clientY;
      clearShareSelection();
      clearTimer();
      timer = window.setTimeout(function () {
        timer = 0;
        if (moved) return;
        clearShareSelection();
        shareOpenedByPress = true;
        shareFinderFormat = false;
        openMenu(pressX, pressY);
      }, 500);
    });

    pathEl.addEventListener('pointermove', function (event) {
      if (!timer) return;
      if (Math.abs(event.clientX - pressX) > 12 || Math.abs(event.clientY - pressY) > 12) {
        moved = true;
        clearTimer();
      }
    });

    pathEl.addEventListener('pointerup', clearTimer);
    pathEl.addEventListener('pointercancel', function () {
      moved = true;
      clearTimer();
    });

    pathEl.addEventListener('contextmenu', function (event) {
      event.preventDefault();
      clearTimer();
      clearShareSelection();
      if (!shareOpenedByPress && event.pointerType !== 'touch') shareFinderFormat = true;
      openMenu(event.clientX, event.clientY);
    });

    pathEl.addEventListener('keydown', function (event) {
      var menuKey = event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10');
      if (!menuKey) return;
      event.preventDefault();
      shareFinderFormat = true;
      var rect = pathEl.getBoundingClientRect();
      openMenu(rect.left, rect.bottom);
    });

    command.addEventListener('click', function (event) {
      event.preventDefault();
      var finderFormat = shareFinderFormat;
      closeMenu(false);
      shareRun(finderFormat);
    });

    document.addEventListener('click', function (event) {
      if (!suppressClick || event.detail === 0) return;
      suppressClick = false;
      event.preventDefault();
      event.stopPropagation();
    }, true);

    document.addEventListener('click', function (event) {
      if (menu.hidden || menu.contains(event.target)) return;
      closeMenu(false);
    });

    document.addEventListener('keydown', function (event) {
      if (menu.hidden) return;
      if (event.key !== 'Escape' && event.keyCode !== 27) return;
      event.preventDefault();
      closeMenu(true);
    });
  })();

  playSyncControls();
})();
