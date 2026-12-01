(function () {
  try {
    var q = new URLSearchParams(location.search);
    function cookie(name) {
      var m = document.cookie.match(new RegExp("(?:^|; )" + name + "=([^;]*)"));
      return m ? decodeURIComponent(m[1]) : "";
    }
    var click = q.get("click_id") || cookie("vf_click") || q.get("c2") || "";
    var site = q.get("c1") || cookie("vf_site") || "";
    var uiq = localStorage.getItem("vf_uiq");
    if (!uiq) {
      uiq = (Date.now().toString(16) + Math.random().toString(16).slice(2)).slice(0, 32);
      localStorage.setItem("vf_uiq", uiq);
    }
    var views = parseInt(localStorage.getItem("vf_views") || "0", 10) + 1;
    localStorage.setItem("vf_views", String(views));

    function send(type, seconds) {
      var body = {
        event_type: type,
        click_ref: click,
        site_ref: site,
        uiq: uiq,
        seconds: seconds || 0,
        views: views
      };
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
          views: views
        });
      }
    }

    if (click) send("js_ready", 0);
    send("page_view", 0);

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
