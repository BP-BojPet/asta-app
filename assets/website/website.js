/* Öffentliche Website: zwei Dinge, die sich mit der Uhrzeit ändern und deshalb im Browser
   gerechnet werden – die statischen Seiten müssen dafür nicht neu erzeugt werden.
   Ohne JavaScript bleibt alles lesbar: Die Karte zeigt dann nur die Zeiten, das Band bleibt stehen. */
(function () {
  var jetzt = new Date();
  var heute = jetzt.getFullYear() + '-' + ('0' + (jetzt.getMonth() + 1)).slice(-2) + '-' + ('0' + jetzt.getDate()).slice(-2);

  // Hinweisband: nur im eingestellten Zeitraum (beide Grenzen einschließlich).
  document.querySelectorAll('.band[data-von], .band[data-bis]').forEach(function (b) {
    var von = b.getAttribute('data-von'), bis = b.getAttribute('data-bis');
    if ((von && heute < von) || (bis && heute > bis)) b.hidden = true;
  });

  // Termine: Vergangenes ausblenden, bis die nächste Ausgabe es ohnehin weglässt.
  document.querySelectorAll('.termin[data-bis]').forEach(function (t) {
    if (t.getAttribute('data-bis') < heute) t.hidden = true;
  });

  // Öffnungszeiten: „Geöffnet · bis 14:00 Uhr" oder „Geschlossen · öffnet morgen um 12:00 Uhr".
  var namen = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];
  var tag = jetzt.getDay();
  var hhmm = ('0' + jetzt.getHours()).slice(-2) + ':' + ('0' + jetzt.getMinutes()).slice(-2);
  document.querySelectorAll('[data-status]').forEach(function (el) {
    var zeiten = {};
    try { zeiten = JSON.parse(el.getAttribute('data-zeiten') || '{}') || {}; } catch (e) { return; }
    var offenBis = '', naechst = '';
    (zeiten[tag] || []).forEach(function (z) { if (hhmm >= z[0] && hhmm < z[1]) offenBis = z[1]; });
    if (!offenBis) {
      for (var i = 0; i < 8 && !naechst; i++) {
        var t = (tag + i) % 7;
        (zeiten[t] || []).forEach(function (z) {
          if (!naechst && (i > 0 || hhmm < z[0])) naechst = (i === 0 ? 'heute' : i === 1 ? 'morgen' : namen[t]) + ' um ' + z[0] + ' Uhr';
        });
      }
    }
    el.classList.toggle('offen', !!offenBis);
    var kurz = el.querySelector('[data-kurz]'), lang = el.querySelector('[data-lang]');
    if (kurz) kurz.textContent = offenBis ? 'Geöffnet' : 'Geschlossen';
    if (lang) lang.textContent = offenBis ? 'bis ' + offenBis + ' Uhr' : (naechst ? 'öffnet ' + naechst : '');
    el.querySelectorAll('[data-tag="' + tag + '"]').forEach(function (li) { li.classList.add('heute'); });
  });
})();
