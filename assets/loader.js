/*
 * Loads The Social Tap tracking script.
 *
 * The values come from window.TheSocialTapLoader, set by wp_localize_script in
 * includes/class-thesocialtap-script.php. `window.TheSocialTap`,
 * `window.TheSocialTapQ`, `window.__TST_LOADED` and the `data-website-id` /
 * `data-tst-*` attributes are fixed by The Social Tap tracking script.
 */
(function (d, w) {
  'use strict';

  // The command queue, up front, so a cookie banner or a conversion call that
  // runs before the script has loaded is remembered instead of thrown away.
  // consent, track and setUserData are queued; the script drains the queue
  // once it is there. Methods an existing object lacks are added.
  w.TheSocialTapQ = w.TheSocialTapQ || [];
  var api = w.TheSocialTap = w.TheSocialTap || {};
  ['consent', 'track', 'setUserData'].forEach(function (method) {
    if (api[method]) return;
    api[method] = function () {
      w.TheSocialTapQ.push({ m: method, a: Array.prototype.slice.call(arguments) });
    };
  });

  var config = w.TheSocialTapLoader;
  if (!config || !config.websiteId || !config.src) return;

  function trackerScript(src) {
    var script = d.createElement('script');
    script.async = true;
    script.src = src;
    script.setAttribute('data-website-id', config.websiteId);
    var attributes = config.attributes || {};
    Object.keys(attributes).forEach(function (name) {
      script.setAttribute(name, attributes[name]);
    });
    return script;
  }

  var s = trackerScript(config.src);

  if (config.fallbackSrc) {
    // A first-party origin can fail without firing onerror: a wildcard DNS
    // record may answer with the web server's own HTML and a 200. So we check
    // `__TST_LOADED`, which the tracking script sets first thing. No flag
    // means somebody else answered, and we fetch the copy from the shared
    // domain. A second copy would not double count: that same flag is the
    // script's own double-load guard.
    w.__thesocialtapFallback = function () {
      if (w.__thesocialtapFellBack) return;
      w.__thesocialtapFellBack = true;
      d.head.appendChild(trackerScript(config.fallbackSrc));
    };
    s.onerror = function () { w.__thesocialtapFallback(); };
    s.onload = function () { if (!w.__TST_LOADED) w.__thesocialtapFallback(); };
  }

  d.head.appendChild(s);
})(document, window);
