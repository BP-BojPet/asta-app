/* Website-Editor (website.php?seite=ID). Hält den Arbeitsstand einer Seite als Daten, baut daraus
   die Bausteinkarten und speichert jede Änderung nach kurzer Pause von selbst. Die Vorschau
   daneben ist die echte Darstellung (website.php?vorschau=…) und lädt nach jedem Speichern neu.

   Fallen:
   - Tippen baut NICHTS neu – sonst springt der Cursor. Nur Umbauten (Einfügen, Verschieben,
     Löschen, Listen-Einträge) zeichnen die Karten neu; welche offen sind, merkt sich `offen`.
   - `_k` ist ein Schlüssel nur für diese Sitzung und wird vor dem Speichern entfernt.
   - Speichern läuft strikt nacheinander (Kette), jede Anfrage schickt den Stand von JETZT und
     den zuletzt bestätigten `rev`. 409 = jemand anderes war schneller: ab da wird nichts mehr
     geschickt, bis neu geladen ist. */
(function () {
  'use strict';
  var datenEl = document.getElementById('we-daten');
  if (!datenEl) return;
  var D = JSON.parse(datenEl.textContent);
  var state = D.fassung;
  state.blocks = Array.isArray(state.blocks) ? state.blocks : [];
  var rev = D.rev;
  var pruefung = D.pruefung || [];
  var medien = D.medien || [];
  var zaehler = 0;
  function neuK() { return 'k' + (++zaehler); }
  state.blocks.forEach(function (b) { b._k = neuK(); });
  var offen = {};

  var liste = document.getElementById('we-bloecke');
  var statusEl = document.getElementById('we-status');
  var frame = document.getElementById('we-frame');
  var rahmen = document.getElementById('we-rahmen');

  // ---- Felder je Baustein --------------------------------------------------------------------
  var FELDER = {
    buehne: [
      { k: 'augenbraue', l: 'Kleine Zeile über der Überschrift', t: 'text', max: 120 },
      { k: 'titel', l: 'Überschrift', t: 'text', max: 160, hilfe: 'Ein Wort in *Sternchen* wird hervorgehoben. Leer = Titel der Seite.' },
      { k: 'lead', l: 'Unterzeile', t: 'area', max: 400 },
      { k: 'sekretariat', l: 'Karte mit den Öffnungszeiten zeigen', t: 'bool', hilfe: 'Die Zeiten selbst stehen unter Website → Einstellungen.' },
      { k: 'kacheln', l: 'Kacheln', t: 'kacheln', max: 12 }
    ],
    text: [
      { k: 'titel', l: 'Überschrift', t: 'text', max: 160 },
      { k: 'inhalt', l: 'Text', t: 'md', max: 20000 }
    ],
    bild: [
      { k: 'medium', l: 'Bild', t: 'medium' },
      { k: 'alt', l: 'Alternativtext', t: 'text', max: 300, hilfe: 'Was ist zu sehen? Leer = Text aus der Bilderablage.' },
      { k: 'dekorativ', l: 'Nur Schmuck – das Bild trägt keinen Inhalt', t: 'bool' },
      { k: 'unterschrift', l: 'Bildunterschrift', t: 'text', max: 300 },
      { k: 'quelle', l: 'Quelle', t: 'text', max: 200, hilfe: 'Leer = Quelle aus der Bilderablage.' }
    ],
    hinweis: [
      { k: 'art', l: 'Art', t: 'wahl', wahl: { info: 'Info', wichtig: 'Wichtig', warnung: 'Warnung' } },
      { k: 'titel', l: 'Überschrift', t: 'text', max: 160 },
      { k: 'text', l: 'Text', t: 'md', max: 5000 }
    ],
    kacheln: [
      { k: 'titel', l: 'Überschrift', t: 'text', max: 160 },
      { k: 'kacheln', l: 'Kacheln', t: 'kacheln', max: 24 }
    ],
    fragen: [
      { k: 'titel', l: 'Überschrift', t: 'text', max: 160, hilfe: 'Leer = „Häufige Fragen".' },
      { k: 'unter', l: 'Text neben den Fragen', t: 'md', max: 2000 },
      { k: 'eintraege', l: 'Fragen', t: 'fragen', max: 50 }
    ],
    termine: [
      { k: 'titel', l: 'Überschrift', t: 'text', max: 160 },
      { k: 'wl', l: 'Veranstaltungen aus was.läuft', t: 'bool' },
      { k: 'stupa', l: 'Sitzungen des StuPa (Datum, Zeit, Ort)', t: 'bool' },
      { k: 'anzahl', l: 'Wie viele', t: 'zahl', min: 1, max: 12, hilfe: 'Die erste erscheint groß. Die Termine kommen von selbst aus der App; Vergangenes fällt von selbst heraus.' }
    ],
    beitraege: [
      { k: 'titel', l: 'Überschrift', t: 'text', max: 160 },
      { k: 'anzahl', l: 'Wie viele', t: 'zahl', min: 0, max: 24, hilfe: '0 = alle – für die Seite, unter der die Beiträge liegen. Sonst die neuesten, mit Link „Alle Beiträge".' }
    ],
    dokumente: [
      { k: 'titel', l: 'Überschrift', t: 'text', max: 160 },
      { k: 'liste', l: 'Dokumente', t: 'doks', max: 40, hilfe: 'Neue Dokumente lädst du unter Website → Dokumente hoch.' }
    ]
  };
  var NEU = {
    buehne: { augenbraue: '', titel: '', lead: '', sekretariat: false, kacheln: [] },
    text: { titel: '', inhalt: '' },
    bild: { medium: 0, alt: '', dekorativ: false, unterschrift: '', quelle: '' },
    hinweis: { art: 'info', titel: '', text: '' },
    kacheln: { titel: '', kacheln: [] },
    fragen: { titel: '', unter: '', eintraege: [{ frage: '', antwort: '' }] },
    termine: { titel: 'Als Nächstes am Campus', wl: true, stupa: true, anzahl: 3 },
    beitraege: { titel: 'Neues vom AStA', anzahl: 3 },
    dokumente: { titel: '', liste: [] }
  };
  var SYMBOL = { buehne: 'ti-layout-navbar', text: 'ti-align-left', bild: 'ti-photo', hinweis: 'ti-info-circle', kacheln: 'ti-layout-grid', fragen: 'ti-help-circle',
    termine: 'ti-calendar-event', beitraege: 'ti-news', dokumente: 'ti-file-download' };

  // ---- Bauhelfer -----------------------------------------------------------------------------
  function el(tag, attr, kinder) {
    var e = document.createElement(tag);
    Object.keys(attr || {}).forEach(function (a) {
      if (a === 'text') e.textContent = attr[a];
      else if (a === 'class') e.className = attr[a];
      else if (a.slice(0, 2) === 'on') e.addEventListener(a.slice(2), attr[a]);
      else if (attr[a] === true) e.setAttribute(a, '');
      else if (attr[a] !== false && attr[a] != null) e.setAttribute(a, attr[a]);
    });
    (kinder || []).forEach(function (k) { if (k) e.appendChild(typeof k === 'string' ? document.createTextNode(k) : k); });
    return e;
  }
  function ic(n) { return el('i', { class: 'ti ' + n, 'aria-hidden': 'true' }); }
  var idZ = 0;
  function neueId() { return 'wef' + (++idZ); }
  function knopf(icon, label, fn, aus) {
    return el('button', { type: 'button', class: 'btn secondary small', title: label, 'aria-label': label, disabled: !!aus, onclick: fn }, [ic(icon)]);
  }
  function hilfe(t) { return t ? el('p', { class: 'small muted we-hilfe', text: t }) : null; }

  function kurz(b) {
    var t = b.titel || b.inhalt || b.text || b.frage || '';
    if (b.typ === 'bild') { var m = medium(b.medium); t = b.unterschrift || b.alt || (m ? m.alt : '') || (m ? '' : 'noch kein Bild'); }
    if (b.typ === 'kacheln' || b.typ === 'buehne') t = (b.titel || '') + (b.kacheln && b.kacheln.length ? ' · ' + b.kacheln.length + ' Kachel' + (b.kacheln.length === 1 ? '' : 'n') : '');
    if (b.typ === 'fragen') t = (b.titel || 'Häufige Fragen') + ' · ' + (b.eintraege || []).length;
    if (b.typ === 'termine') t = (b.titel || '') + ' · ' + [b.wl ? 'was.läuft' : '', b.stupa ? 'StuPa' : ''].filter(Boolean).join(' + ');
    if (b.typ === 'beitraege') t = (b.titel || '') + ' · ' + (+b.anzahl ? 'die neuesten ' + b.anzahl : 'alle');
    if (b.typ === 'dokumente') t = (b.titel || '') + ' · ' + (b.liste || []).length + ' Dokument' + ((b.liste || []).length === 1 ? '' : 'e');
    t = String(t).replace(/[#*>\[\]]/g, '').replace(/\s+/g, ' ').trim();
    return t.length > 60 ? t.slice(0, 58) + '…' : t;
  }
  function medium(id) { for (var i = 0; i < medien.length; i++) if (medien[i].id === +id) return medien[i]; return null; }
  function bildUrl(m) { return 'website.php?medium=' + encodeURIComponent(m.file + '-800.jpg'); }

  // ---- Einzelne Felder -----------------------------------------------------------------------
  function feldText(obj, f, mehrzeilig) {
    var id = neueId();
    var inp = el(mehrzeilig ? 'textarea' : 'input', { id: id, type: mehrzeilig ? null : 'text', maxlength: f.max || 300, rows: mehrzeilig ? 2 : null });
    inp.value = obj[f.k] || '';
    inp.addEventListener('input', function () { obj[f.k] = inp.value; geaendert(true); });
    return el('div', { class: 'form-row' }, [el('label', { for: id, text: f.l }), inp, hilfe(f.hilfe)]);
  }
  function feldMd(obj, f) {
    var id = neueId();
    var ta = el('textarea', { id: id, rows: 6, maxlength: f.max || 5000 });
    ta.value = obj[f.k] || '';
    ta.addEventListener('input', function () { obj[f.k] = ta.value; geaendert(true); });
    var leiste = el('div', { class: 'fmt-leiste', 'data-fmt-for': id }, [
      el('button', { type: 'button', class: 'btn secondary small', 'data-fmt': 'ueberschrift', title: 'Zwischenüberschrift' }, [ic('ti-heading'), ' Überschrift']),
      el('button', { type: 'button', class: 'btn secondary small', 'data-fmt': 'fett', title: 'Fett' }, [ic('ti-bold'), ' Fett']),
      el('button', { type: 'button', class: 'btn secondary small', 'data-fmt': 'liste', title: 'Liste' }, [ic('ti-list'), ' Liste']),
      el('button', { type: 'button', class: 'btn secondary small', 'data-fmt': 'link', title: 'Link' }, [ic('ti-link'), ' Link'])
    ]);
    return el('div', { class: 'form-row' }, [el('label', { for: id, text: f.l }), leiste, ta,
      hilfe(f.hilfe || '## Überschrift · **fett** · *kursiv* · - Liste · [Linktext](https://… oder /seite/) · Leerzeile = neuer Absatz')]);
  }
  function feldBool(obj, f) {
    var cb = el('input', { type: 'checkbox' });
    cb.checked = !!obj[f.k];
    cb.addEventListener('change', function () { obj[f.k] = cb.checked; geaendert(true); });
    return el('div', { class: 'form-row' }, [el('label', { class: 'wl-sw' }, [cb, el('span', { class: 'wl-sw-track' }), el('span', { text: f.l })]), hilfe(f.hilfe)]);
  }
  function feldZahl(obj, f) {
    var id = neueId();
    var inp = el('input', { type: 'number', id: id, min: f.min, max: f.max, step: 1, inputmode: 'numeric', style: 'max-width:8rem' });
    inp.value = obj[f.k] != null ? obj[f.k] : f.min;
    inp.addEventListener('input', function () { var v = parseInt(inp.value, 10); if (!isNaN(v)) { obj[f.k] = Math.max(f.min, Math.min(f.max, v)); geaendert(true); } });
    return el('div', { class: 'form-row' }, [el('label', { for: id, text: f.l }), inp, hilfe(f.hilfe)]);
  }
  function feldDok(e) {
    var id = neueId();
    var sel = el('select', { id: id });
    sel.appendChild(el('option', { value: '0', text: '– Dokument wählen –' }));
    (D.dokumente || []).forEach(function (d) {
      var o = el('option', { value: String(d.id), text: d.title + ' (' + d.pfad + ')' });
      if (+e.dok === d.id) o.selected = true;
      sel.appendChild(o);
    });
    sel.addEventListener('change', function () { e.dok = +sel.value; geaendert(true); });
    return el('div', { class: 'form-row' }, [el('label', { for: id, text: 'Dokument' }), sel]);
  }
  function feldWahl(obj, f, optionen) {
    var id = neueId();
    var sel = el('select', { id: id });
    Object.keys(optionen).forEach(function (w) { var o = el('option', { value: w, text: optionen[w] }); if (obj[f.k] === w) o.selected = true; sel.appendChild(o); });
    sel.addEventListener('change', function () { obj[f.k] = sel.value; geaendert(true); });
    return el('div', { class: 'form-row' }, [el('label', { for: id, text: f.l }), sel]);
  }
  // Ziel einer Kachel: eine Seite der Website (seite:ID, folgt Umbenennungen) oder eine Adresse.
  function feldZiel(obj) {
    var id = neueId();
    var sel = el('select', { id: id });
    sel.appendChild(el('option', { value: '', text: '– Ziel wählen –' }));
    var istSeite = /^seite:\d+$/.test(obj.ziel || '');
    D.seiten.forEach(function (s) {
      var o = el('option', { value: 'seite:' + s.id, text: s.title + ' (' + s.pfad + ')' + (s.status === 'live' ? '' : ' – nicht online') });
      if (obj.ziel === 'seite:' + s.id) o.selected = true;
      sel.appendChild(o);
    });
    var adr = el('option', { value: '__adr', text: 'Andere Adresse …' });
    if (obj.ziel && !istSeite) adr.selected = true;
    sel.appendChild(adr);
    var inp = el('input', { type: 'text', placeholder: 'https://… oder /pfad/', maxlength: 300, 'aria-label': 'Adresse des Ziels' });
    inp.value = istSeite ? '' : (obj.ziel || '');
    inp.hidden = !(obj.ziel && !istSeite);
    sel.addEventListener('change', function () {
      inp.hidden = sel.value !== '__adr';
      obj.ziel = sel.value === '__adr' ? inp.value.trim() : sel.value;
      if (!inp.hidden) inp.focus();
      geaendert(true);
    });
    inp.addEventListener('input', function () { obj.ziel = inp.value.trim(); geaendert(true); });
    return el('div', { class: 'form-row' }, [el('label', { for: id, text: 'Führt zu' }), sel, inp]);
  }
  function feldMedium(obj) {
    var m = medium(obj.medium);
    var kinder = [];
    if (m) kinder.push(el('img', { src: bildUrl(m), alt: '', class: 'we-bild-vorschau', width: m.w, height: m.h }));
    else if (+obj.medium > 0) kinder.push(el('p', { class: 'small muted', text: 'Dieses Bild gibt es nicht mehr.' }));
    kinder.push(el('div', { class: 'we-zeile' }, [
      el('button', { type: 'button', class: 'btn secondary small', onclick: function () { bildWaehlen(obj); } }, [ic('ti-photo'), m ? ' Anderes Bild' : ' Bild wählen']),
      m ? el('button', { type: 'button', class: 'btn secondary small', onclick: function () { obj.medium = 0; geaendert(); render(); } }, [ic('ti-x'), ' Entfernen']) : null
    ]));
    return el('div', { class: 'form-row' }, [el('label', { text: 'Bild' })].concat(kinder));
  }

  // Listen in einem Baustein (Kacheln, Fragen): eigene kleine Karten mit Verschieben/Entfernen.
  function feldListe(obj, f, neu, felder, name) {
    var arr = obj[f.k] = Array.isArray(obj[f.k]) ? obj[f.k] : [];
    var box = el('div', { class: 'we-liste' }, [el('div', { class: 'we-liste-kopf', text: f.l })]);
    arr.forEach(function (e, i) {
      var titel = name + ' ' + (i + 1);
      box.appendChild(el('div', { class: 'we-eintrag' }, [
        el('div', { class: 'we-eintrag-kopf' }, [
          el('span', { class: 'small', text: titel }),
          el('span', { class: 'we-block-a' }, [
            knopf('ti-arrow-up', titel + ' nach oben', function () { arr.splice(i - 1, 0, arr.splice(i, 1)[0]); geaendert(); render(); }, i === 0),
            knopf('ti-arrow-down', titel + ' nach unten', function () { arr.splice(i + 1, 0, arr.splice(i, 1)[0]); geaendert(); render(); }, i === arr.length - 1),
            knopf('ti-trash', titel + ' entfernen', function () { arr.splice(i, 1); geaendert(); render(); })
          ])
        ])
      ].concat(felder(e))));
    });
    if (arr.length < f.max) {
      box.appendChild(el('button', { type: 'button', class: 'btn secondary small', onclick: function () { arr.push(neu()); geaendert(); render(); } },
        [ic('ti-plus'), ' ' + name]));
    }
    return box;
  }
  function kachelFelder(k) {
    return [
      feldText(k, { k: 'titel', l: 'Titel', max: 80 }),
      feldText(k, { k: 'text', l: 'Kurzer Text (optional)', max: 160 }),
      el('div', { class: 'we-zwei' }, [feldWahl(k, { k: 'symbol', l: 'Symbol' }, D.symbole), feldWahl(k, { k: 'farbe', l: 'Farbe' }, D.farben)]),
      feldZiel(k)
    ];
  }
  function frageFelder(q) {
    return [feldText(q, { k: 'frage', l: 'Frage', max: 300 }), feldMd(q, { k: 'antwort', l: 'Antwort', max: 10000 })];
  }

  function felder(b) {
    return (FELDER[b.typ] || []).map(function (f) {
      if (f.t === 'text') return feldText(b, f, false);
      if (f.t === 'area') return feldText(b, f, true);
      if (f.t === 'md') return feldMd(b, f);
      if (f.t === 'bool') return feldBool(b, f);
      if (f.t === 'wahl') return feldWahl(b, f, f.wahl);
      if (f.t === 'medium') return feldMedium(b);
      if (f.t === 'kacheln') return feldListe(b, f, function () { return { titel: '', text: '', symbol: 'info', farbe: 'blau', ziel: '' }; }, kachelFelder, 'Kachel');
      if (f.t === 'fragen') return feldListe(b, f, function () { return { frage: '', antwort: '' }; }, frageFelder, 'Frage');
      if (f.t === 'zahl') return feldZahl(b, f);
      if (f.t === 'doks') {
        var box = feldListe(b, f, function () { return { dok: 0 }; }, function (e) { return [feldDok(e)]; }, 'Dokument');
        if (!(D.dokumente || []).length) box.appendChild(hilfe('Noch keine Dokumente – lade sie unter Website → Dokumente hoch.'));
        return box;
      }
      return null;
    });
  }

  // ---- Bausteinkarten ------------------------------------------------------------------------
  function hatBuehne() { return state.blocks.length > 0 && state.blocks[0].typ === 'buehne'; }

  function einfueger(pos) {
    var menue = el('div', { class: 'we-einfuegen-menue', hidden: true });
    Object.keys(D.bausteine).forEach(function (typ) {
      if (typ === 'buehne' && (pos !== 0 || hatBuehne())) return;
      menue.appendChild(el('button', { type: 'button', class: 'btn secondary small', onclick: function () {
        var b = JSON.parse(JSON.stringify(NEU[typ])); b.typ = typ; b._k = neuK();
        state.blocks.splice(pos, 0, b);
        offen[b._k] = true;
        geaendert(); render();
        var neu = liste.querySelector('[data-k="' + b._k + '"] input, [data-k="' + b._k + '"] textarea, [data-k="' + b._k + '"] button');
        if (neu) neu.focus();
      } }, [ic(SYMBOL[typ]), ' ' + D.bausteine[typ]]));
    });
    var auf = el('button', { type: 'button', class: 'we-einfuegen-knopf', 'aria-expanded': 'false', 'aria-label': 'Baustein hier einfügen' }, [ic('ti-plus')]);
    auf.addEventListener('click', function () {
      var zu = !menue.hidden;
      liste.querySelectorAll('.we-einfuegen-menue').forEach(function (m) { m.hidden = true; });
      liste.querySelectorAll('.we-einfuegen-knopf').forEach(function (k) { k.setAttribute('aria-expanded', 'false'); });
      menue.hidden = zu;
      auf.setAttribute('aria-expanded', zu ? 'false' : 'true');
    });
    return el('div', { class: 'we-einfuegen' }, [auf, menue]);
  }

  function karte(b, i) {
    var name = D.bausteine[b.typ] || b.typ;
    var istOffen = !!offen[b._k];
    var oben = i === 0 || (i === 1 && hatBuehne());
    var feldBox = el('div', { class: 'we-block-felder', hidden: !istOffen }, istOffen ? felder(b) : []);
    var kopfKnopf = el('button', { type: 'button', class: 'we-auf', 'aria-expanded': istOffen ? 'true' : 'false' }, [
      ic(istOffen ? 'ti-chevron-down' : 'ti-chevron-right'), ic(SYMBOL[b.typ] || 'ti-square'),
      el('strong', { text: name }), el('span', { class: 'small muted we-kurz', text: kurz(b) }),
      b.aus ? el('span', { class: 'pill' }, [ic('ti-eye-off'), ' ausgeblendet']) : null
    ]);
    kopfKnopf.addEventListener('click', function () { offen[b._k] = !offen[b._k]; render(); });
    var aktionen = el('div', { class: 'we-block-a' }, b.typ === 'buehne' ? [
      knopf(b.aus ? 'ti-eye' : 'ti-eye-off', b.aus ? name + ' wieder zeigen' : name + ' ausblenden', function () { b.aus = !b.aus; geaendert(); render(); }),
      knopf('ti-trash', name + ' löschen', function () { loeschen(i); })
    ] : [
      knopf('ti-arrow-up', name + ' nach oben', function () { state.blocks.splice(i - 1, 0, state.blocks.splice(i, 1)[0]); geaendert(); render(); }, oben),
      knopf('ti-arrow-down', name + ' nach unten', function () { state.blocks.splice(i + 1, 0, state.blocks.splice(i, 1)[0]); geaendert(); render(); }, i === state.blocks.length - 1),
      knopf('ti-copy', name + ' duplizieren', function () {
        var c = JSON.parse(JSON.stringify(b)); c._k = neuK(); offen[c._k] = true;
        state.blocks.splice(i + 1, 0, c); geaendert(); render();
      }),
      knopf(b.aus ? 'ti-eye' : 'ti-eye-off', b.aus ? name + ' wieder zeigen' : name + ' ausblenden', function () { b.aus = !b.aus; geaendert(); render(); }),
      knopf('ti-trash', name + ' löschen', function () { loeschen(i); })
    ]);
    return el('section', { class: 'card we-block' + (b.aus ? ' aus' : '') + (istOffen ? ' offen' : ''), 'data-k': b._k, 'aria-label': name }, [
      el('div', { class: 'we-block-kopf' }, [kopfKnopf, aktionen]), feldBox
    ]);
  }

  function loeschen(i) {
    var weg = state.blocks.splice(i, 1)[0];
    geaendert(); render();
    var name = D.bausteine[weg.typ] || 'Baustein';
    var t = el('div', { class: 'toast toast-info' }, [ic('ti-trash'),
      el('div', { class: 'toast-msg' }, [name + ' gelöscht. ',
        el('button', { type: 'button', class: 'btn secondary small', onclick: function () {
          state.blocks.splice(Math.min(i, state.blocks.length), 0, weg);
          if (weg.typ === 'buehne' && i !== 0) state.blocks.unshift(state.blocks.splice(state.blocks.indexOf(weg), 1)[0]);
          geaendert(); render();
          if (t.parentNode) t.parentNode.removeChild(t);
        } }, [ic('ti-arrow-back-up'), ' Rückgängig'])]),
      el('button', { type: 'button', class: 'toast-x', 'aria-label': 'Meldung schließen' }, [ic('ti-x')]),
      el('span', { class: 'toast-bar' })]);
    if (window.astaToastNode) window.astaToastNode(t, 9000);
  }

  function render() {
    var y = window.scrollY;
    liste.innerHTML = '';
    if (!hatBuehne()) liste.appendChild(einfueger(0));
    state.blocks.forEach(function (b, i) {
      liste.appendChild(karte(b, i));
      liste.appendChild(einfueger(i + 1));
    });
    if (!state.blocks.length) liste.insertBefore(el('p', { class: 'small muted', text: 'Noch keine Bausteine – mit + fügst du den ersten ein.' }), liste.firstChild);
    window.scrollTo(0, y);
  }

  // ---- Prüfung -------------------------------------------------------------------------------
  function zeigePruefung() {
    var ul = document.getElementById('we-pruefung');
    if (!ul) return;
    ul.innerHTML = '';
    var art = { barriere: ['ti-accessible-off', 'Barriere'], leer: ['ti-eye-off', 'Erscheint nicht'], tipp: ['ti-bulb', 'Tipp'] };
    if (!pruefung.length) { ul.appendChild(el('li', { class: 'ok' }, [ic('ti-circle-check'), ' Nichts zu beanstanden.'])); return; }
    pruefung.forEach(function (p) {
      var a = art[p.art] || art.tipp;
      var li = el('li', { class: 'p-' + p.art }, [ic(a[0]), el('span', {}, [el('strong', { text: a[1] + ': ' }), p.text])]);
      if (p.block !== null && p.block !== undefined && state.blocks[p.block]) {
        var k = state.blocks[p.block]._k;
        li.appendChild(el('button', { type: 'button', class: 'btn secondary small', onclick: function () {
          offen[k] = true; render();
          var c = liste.querySelector('[data-k="' + k + '"]');
          if (c) { c.scrollIntoView({ behavior: 'smooth', block: 'start' }); var f = c.querySelector('.we-block-felder input, .we-block-felder textarea'); if (f) f.focus({ preventScroll: true }); }
        } }, ['Zeigen']));
      }
      ul.appendChild(li);
    });
  }

  // ---- Speichern -----------------------------------------------------------------------------
  var timer = null, dirty = false, gesperrt = false, kette = Promise.resolve();
  function status(art, text) {
    if (!statusEl) return;
    var icon = { ok: 'ti-circle-check', wartet: 'ti-pencil', speichert: 'ti-loader-2', fehler: 'ti-alert-triangle', konflikt: 'ti-alert-triangle' }[art];
    statusEl.className = 'we-status small s-' + art;
    statusEl.innerHTML = '';
    statusEl.appendChild(ic(icon));
    statusEl.appendChild(document.createTextNode(' ' + (text || { ok: 'Gespeichert', wartet: 'Ungespeichert …', speichert: 'Speichert …' }[art] || '')));
    if (art === 'konflikt') statusEl.appendChild(el('button', { type: 'button', class: 'btn secondary small', onclick: function () { dirty = false; location.reload(); } }, ['Neu laden']));
  }
  function geaendert(getippt) {
    if (gesperrt) return;
    dirty = true;
    status('wartet');
    clearTimeout(timer);
    timer = setTimeout(speichern, getippt ? 900 : 250);
    var t = document.getElementById('we-titel-anzeige');
    if (t) t.textContent = state.title || '';
  }
  function ohneK(b) { return JSON.parse(JSON.stringify(b, function (k, v) { return k === '_k' ? undefined : v; })); }
  function speichern() {
    clearTimeout(timer); timer = null;
    if (!dirty || gesperrt) return kette;
    kette = kette.then(function () {
      if (!dirty || gesperrt) return;
      dirty = false;
      var fd = new FormData();
      fd.append('csrf', D.csrf); fd.append('action', 'speichern'); fd.append('id', D.id); fd.append('rev', rev);
      fd.append('fassung', JSON.stringify({ title: state.title, description: state.description, blocks: state.blocks.map(ohneK) }));
      status('speichert');
      return fetch('website.php', { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (r) { return r.json().then(function (j) { return { code: r.status, j: j }; }); })
        .then(function (res) {
          if (res.j.ok) {
            rev = res.j.rev;
            pruefung = res.j.pruefung || [];
            zeigePruefung();
            pillUnveroeffentlicht(!!res.j.geaendert);
            if (!dirty) status('ok');
            vorschauNeu();
          } else if (res.code === 409) {
            gesperrt = true; status('konflikt', res.j.msg);
          } else {
            dirty = true; status('fehler', res.j.msg || 'Speichern ging nicht.');
          }
        })
        .catch(function () {
          dirty = true;
          status('fehler', 'Keine Verbindung – nächster Versuch in ein paar Sekunden.');
          timer = setTimeout(speichern, 5000);
        });
    });
    return kette;
  }
  function pillUnveroeffentlicht(an) {
    var box = document.getElementById('we-pills');
    if (!box) return;
    var p = box.querySelector('.pill-important');
    if (an && !p && D.fassung && box.textContent.indexOf('online') !== -1) {
      box.appendChild(document.createTextNode(' '));
      box.appendChild(el('span', { class: 'pill pill-important' }, [ic('ti-point-filled'), ' unveröffentlichte Änderungen']));
    } else if (!an && p) p.remove();
  }
  window.addEventListener('beforeunload', function (e) { if (dirty && !gesperrt) { speichern(); e.preventDefault(); e.returnValue = ''; } });
  document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden') speichern(); });

  // Seitentitel und Beschreibung oben.
  document.querySelectorAll('[data-feld]').forEach(function (f) {
    f.addEventListener('input', function () { state[f.getAttribute('data-feld')] = f.value; geaendert(true); });
  });

  // ---- Vorschau ------------------------------------------------------------------------------
  var geraet = 'handy';
  function vorschauNeu() {
    if (!frame) return;
    var y = 0;
    try { y = frame.contentWindow.scrollY; } catch (e) { /* noch nicht geladen */ }
    frame.addEventListener('load', function zurueck() {
      frame.removeEventListener('load', zurueck);
      try { frame.contentWindow.scrollTo(0, y); } catch (e) { /* egal */ }
    });
    frame.src = D.vorschau + '&_=' + rev;
  }
  // Desktop: in voller Breite (1280 px) rechnen und verkleinert zeigen – so sieht man das echte Layout.
  function massstab() {
    if (!frame || !rahmen) return;
    if (geraet === 'desktop') {
      var s = Math.min(1, rahmen.clientWidth / 1280);
      frame.style.width = '1280px';
      frame.style.height = (rahmen.clientHeight / s) + 'px';
      frame.style.transform = 'scale(' + s + ')';
    } else {
      frame.style.width = ''; frame.style.height = ''; frame.style.transform = '';
    }
  }
  document.querySelectorAll('[data-geraet]').forEach(function (b) {
    b.addEventListener('click', function () {
      geraet = b.getAttribute('data-geraet');
      document.querySelectorAll('[data-geraet]').forEach(function (x) {
        var an = x === b; x.classList.toggle('on', an); x.setAttribute('aria-pressed', an ? 'true' : 'false');
      });
      rahmen.classList.toggle('handy', geraet === 'handy');
      rahmen.classList.toggle('desktop', geraet === 'desktop');
      massstab();
    });
  });
  window.addEventListener('resize', massstab);

  // ---- Bild wählen ---------------------------------------------------------------------------
  var dlg = document.getElementById('we-medien');
  var fuer = null;
  function rasterBauen() {
    var r = document.getElementById('we-medien-raster');
    r.innerHTML = '';
    if (!medien.length) r.appendChild(el('p', { class: 'small muted', text: 'Noch keine Bilder in der Ablage – lade unten das erste hoch.' }));
    medien.forEach(function (m) {
      r.appendChild(el('button', { type: 'button', class: 'we-medien-wahl' + (fuer && +fuer.medium === m.id ? ' gewaehlt' : ''), onclick: function () {
        fuer.medium = m.id; dlg.close(); geaendert(); render();
      } }, [el('img', { src: bildUrl(m), alt: '', loading: 'lazy' }), el('span', { class: 'small', text: m.alt || 'ohne Alternativtext' })]));
    });
  }
  function bildWaehlen(obj) {
    fuer = obj;
    rasterBauen();
    if (dlg.showModal) dlg.showModal(); else dlg.setAttribute('open', '');
  }
  if (dlg) {
    dlg.querySelector('[data-schliessen]').addEventListener('click', function () { dlg.close(); });
    var hoch = document.getElementById('we-hochladen');
    if (hoch) hoch.addEventListener('submit', function (e) {
      e.preventDefault();
      var fd = new FormData(hoch);
      fd.append('csrf', D.csrf); fd.append('action', 'medium_hochladen'); fd.append('ajax', '1');
      var k = hoch.querySelector('button[type=submit]');
      k.disabled = true;
      fetch('website.php', { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          k.disabled = false;
          if (!j.ok) { if (window.astaToast) window.astaToast(j.msg, 'error'); return; }
          medien.unshift(j.medium);
          hoch.reset();
          if (fuer) { fuer.medium = j.medium.id; dlg.close(); geaendert(); render(); }
        })
        .catch(function () { k.disabled = false; if (window.astaToast) window.astaToast('Hochladen ging nicht – Verbindung prüfen.', 'error'); });
    });
  }

  // ---- Veröffentlichen: erst speichern, bei Barrieren nachfragen ------------------------------
  var pub = document.getElementById('we-veroeffentlichen');
  if (pub) pub.addEventListener('submit', function (e) {
    e.preventDefault();
    speichern().then(function () {
      if (dirty || gesperrt) { if (window.astaToast) window.astaToast('Erst muss gespeichert sein – siehe Hinweis oben.', 'error'); return; }
      var n = pruefung.filter(function (p) { return p.art === 'barriere'; }).length;
      if (n && window.astaConfirm) {
        window.astaConfirm({
          title: 'Trotzdem veröffentlichen?', icon: 'ti-accessible',
          message: 'Die Prüfung meldet ' + n + (n === 1 ? ' Barriere' : ' Barrieren') + '. Manche Menschen kommen mit dieser Seite dann nicht zurecht.',
          buttons: [{ label: 'Erst beheben', class: 'secondary' }, { label: 'Trotzdem veröffentlichen', onClick: function () { pub.submit(); } }]
        });
      } else pub.submit();
    });
  });

  render();
  zeigePruefung();
  massstab();
})();
