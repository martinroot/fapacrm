(function () {
  try {
    var q = new URLSearchParams(location.search);
    function cookie(name) {
      var m = document.cookie.match(new RegExp("(?:^|; )" + name + "=([^;]*)"));
      return m ? decodeURIComponent(m[1]) : "";
    }
    // Canonical attribution: URL/cookie only. Landing ?cid= is an internal row id and is never used here.
    var click = q.get("click_id") || cookie("vf_click") || q.get("c2") || "";
    var site = q.get("c1") || cookie("vf_site") || "";
    // Lead2/first-page URLs carry the internal clicks.id as ?cid=; send it so the local proxy can resolve it.
    var cid = q.get("cid") || (window.__cid_int ? String(window.__cid_int) : "") || "";
    if (!/^\d+$/.test(cid)) cid = "";
    var uiq = localStorage.getItem("vf_uiq");
    if (!uiq) {
      uiq = (Date.now().toString(16) + Math.random().toString(16).slice(2)).slice(0, 32);
      localStorage.setItem("vf_uiq", uiq);
    }
    var views = parseInt(localStorage.getItem("vf_views") || "0", 10) + 1;
    localStorage.setItem("vf_views", String(views));

    var activeSec = 0;
    var maxScroll = 0;
    var sentScroll = {};

    function send(type, seconds, extra) {
      var body = {
        event_type: type,
        click_ref: click,
        site_ref: site,
        click_id_int: cid,
        uiq: uiq,
        seconds: seconds || 0,
        views: views
      };
      if (extra && typeof extra.scroll === "number") body.scroll = extra.scroll;
      fetch("/js-event.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(body),
        keepalive: true
      }).catch(function () {});
      if (window.vibeGoal && click) {
        window.vibeGoal(type === "video_watch10" ? "Goal1" : "Goal2", {
          click_id: click,
          site_id: site,
          seconds: seconds || 0,
          views: views,
          scroll: maxScroll
        });
      }
    }

    function behavior(force) {
      if (!click && !cid) return;
      if (force) { send("behavior", activeSec, {scroll: maxScroll}); return; }
      [25, 50, 75, 100].forEach(function (threshold) {
        if (maxScroll >= threshold && !sentScroll[threshold]) {
          sentScroll[threshold] = 1;
          send("behavior", activeSec, {scroll: maxScroll});
        }
      });
    }

    function trackScroll() {
      var doc = document.documentElement;
      var scrollable = Math.max(0, doc.scrollHeight - window.innerHeight);
      var pct = scrollable > 0 ? Math.round(window.scrollY / scrollable * 100) : 100;
      if (pct > maxScroll) maxScroll = Math.min(100, Math.max(0, pct));
      behavior(false);
    }

    // js_ready is the bot/JS proof; page_view increments by one per loaded page.
    if (click || cid) send("js_ready", 0);
    if ((click && site) || cid) send("page_view", 0);
    window.addEventListener("scroll", trackScroll, {passive: true});
    trackScroll();

    setInterval(function () {
      if (document.visibilityState !== "visible") return;
      activeSec += 5;
      if (activeSec === 5 || activeSec % 15 === 0) behavior(true);
    }, 5000);
    window.addEventListener("pagehide", function () { behavior(true); });

    var watched = 0;
    var fired = false;
    setInterval(function () {
      if (fired || document.visibilityState !== "visible") return;
      var playing = Array.prototype.some.call(document.querySelectorAll("video"), function (v) {
        return !v.paused && !v.ended && v.readyState > 2;
      });
      if (!playing) return;
      watched += 1;
      if (watched >= 10) {
        fired = true;
        send("video_watch10", watched);
      }
    }, 1000);
  } catch (e) {}
})();
