(function (window, document) {
  'use strict';

  var config = window.TheSocialTapWooEvents;
  if (!config) return;

  // This page's own events (a pending add-to-cart, ViewContent, the checkout),
  // in the order the server put them. They only need the queue, so they go
  // out even where the AJAX listener below cannot run.
  // TheSocialTapQ is the queue name fixed by The Social Tap tracking script.
  if (Array.isArray(config.pageEvents) && config.pageEvents.length) {
    window.TheSocialTapQ = window.TheSocialTapQ || [];
    config.pageEvents.forEach(function (event) {
      if (!Array.isArray(event) || event.length !== 3) return;
      window.TheSocialTapQ.push({ m: 'trackEcommerce', a: [event[0], event[1], event[2]] });
    });
  }

  if (!config.url || !config.nonce || !window.fetch) return;

  var inFlight = false;
  var checkAgain = false;

  function report(events) {
    if (!Array.isArray(events)) return;
    // TheSocialTapQ is the queue name fixed by The Social Tap tracking script.
    window.TheSocialTapQ = window.TheSocialTapQ || [];
    events.forEach(function (event) {
      if (!event || event.name !== 'AddToCart' || !event.params ||
          typeof event.actionId !== 'string') return;
      window.TheSocialTapQ.push({ m: 'trackEcommerce',
        a: [event.name, event.params, event.actionId] });
    });
  }

  async function checkCartEvents() {
    if (inFlight) { checkAgain = true; return; }
    inFlight = true;
    try {
      do {
        checkAgain = false;
        try {
          var body = new URLSearchParams({ action: 'thesocialtap_cart_events', nonce: config.nonce });
          var response = await window.fetch(config.url, { method: 'POST',
            credentials: 'same-origin', cache: 'no-store', body: body });
          if (!response.ok) return;
          var result = await response.json();
          if (result && result.success && result.data) report(result.data.events);
        } catch (_error) {
          // If the request never reaches WordPress, the next page drains it.
          return;
        }
      } while (checkAgain);
    } finally {
      inFlight = false;
    }
  }

  if (window.jQuery && document.body) {
    window.jQuery(document.body).on('added_to_cart', checkCartEvents);
  }
  document.addEventListener('wc-blocks_added_to_cart', checkCartEvents);
})(window, document);
