(function () {
  'use strict';

  var input = document.getElementById('photo-search');
  var photoForm = document.getElementById('photo-search-form');
  var trigger = document.getElementById('photo-search-trigger');
  var panel = document.getElementById('visual-search-panel');
  var status = document.getElementById('visual-search-status');
  var results = document.getElementById('visual-search-results');
  var close = document.getElementById('visual-search-close');
  if (!input || !panel || !status || !results) return;

  function offerPagePath(value) {
    if (typeof value !== 'string' || value === '') return '';
    try {
      var parsed = new URL(value);
      if (parsed.origin !== 'https://palv.org' || parsed.username || parsed.password
          || parsed.port || parsed.search || parsed.hash) return '';
      var parts = parsed.pathname.split('/');
      if (parts.shift() !== '' || parts.some(function (part) { return part === ''; })) return '';
      var locale = '';
      if (parts.length === 3) {
        if (!/^[a-z]{2}(?:-[a-z0-9]{2,8})?$/i.test(parts[0])) return '';
        locale = parts.shift();
      }
      if (parts.length !== 2 || parts[0] !== 'offer' || !/^\d+-[a-z0-9-]+$/i.test(parts[1])) return '';
      var path = '/' + (locale ? locale + '/' : '') + parts[0] + '/' + parts[1];
      return parsed.pathname === path ? path : '';
    } catch (error) {
      return '';
    }
  }

  if (photoForm && trigger) {
    photoForm.hidden = true;
    if (photoForm.style) photoForm.style.display = 'none';
    trigger.hidden = false;
    if (trigger.style) trigger.style.display = '';
  }
  if (trigger) trigger.addEventListener('click', function () { input.click(); });
  if (close) close.addEventListener('click', function () {
    panel.hidden = true;
    if (trigger && typeof trigger.focus === 'function') trigger.focus();
  });

  window.palvVisualSearch = async function (control) {
    var file = control && control.files ? control.files[0] : null;
    if (!file) return;

    panel.hidden = false;
    status.textContent = 'Searching by photo…';
    results.replaceChildren();

    var payload = new FormData();
    payload.append('photo', file);
    try {
      var response = await fetch('/api/visual-search', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'X-Palv-Request': '1' },
        body: payload
      });
      var data = await response.json();
      if (!response.ok) {
        status.textContent = data.error || 'Photo search could not be completed. Try another image.';
        return;
      }

      status.textContent = typeof data.note === 'string' && data.note
        ? data.note
        : 'Visual search finished.';
      (Array.isArray(data.offers) ? data.offers : []).forEach(function (offer) {
        var card = document.createElement('article');
        card.className = 'card';
        var heading = document.createElement('h3');
        var title = String(offer.title || 'Offer');
        var href = offerPagePath(offer.url);
        if (href) {
          var link = document.createElement('a');
          link.href = href;
          link.textContent = title;
          heading.appendChild(link);
        } else {
          heading.textContent = title;
        }
        card.appendChild(heading);
        if (offer.price !== undefined && offer.price !== null) {
          var price = document.createElement('p');
          price.className = 'price';
          price.textContent = String(offer.price) + (offer.currency ? ' ' + String(offer.currency) : '');
          card.appendChild(price);
        }
        results.appendChild(card);
      });
    } catch (error) {
      status.textContent = 'Photo search is temporarily unavailable. Try again or search by product name.';
    } finally {
      // Clearing the native file input lets the user choose the same file again.
      try { control.value = ''; } catch (error) {}
    }
  };

  if (typeof input.addEventListener === 'function') {
    input.addEventListener('change', function () { window.palvVisualSearch(input); });
  }
})();
