/**
 * Link Bench admin: preview, live check, parent search, and URL capture.
 *
 * Purpose: Drive the Tools screen without a full reload for each guess.
 * Created: 2026-11-30
 * Modified: 2026-11-30
 * Author: Doug Hesseltine
 * Version: 1.7.0
 */
(function () {
  "use strict";

  if (!window.linkBench) {
    return;
  }

  var REMAP_KEY = "linkBenchRemap";
  var ACTIVE_KEY = "linkBenchActive";
  var timers = {};

  function readRemap() {
    try {
      return JSON.parse(sessionStorage.getItem(REMAP_KEY)) || {};
    } catch (error) {
      return {};
    }
  }

  function writeRemap(map) {
    sessionStorage.setItem(REMAP_KEY, JSON.stringify(map));
  }

  function post(action, fields) {
    var body = new URLSearchParams();
    body.set("action", action);
    body.set("_ajax_nonce", linkBench.nonce);
    Object.keys(fields).forEach(function (key) {
      body.set(key, fields[key]);
    });
    return fetch(linkBench.ajax, {
      method: "POST",
      credentials: "same-origin",
      headers: { "Content-Type": "application/x-www-form-urlencoded" },
      body: body.toString()
    }).then(function (response) {
      return response.json();
    });
  }

  function hostOf(url) {
    try {
      return new URL(url).host.toLowerCase();
    } catch (error) {
      return "";
    }
  }

  function originOf(url) {
    try {
      var parsed = new URL(url);
      return parsed.protocol + "//" + parsed.host;
    } catch (error) {
      return "";
    }
  }

  function joinUrl(base, path) {
    base = (base || "").trim().replace(/\/+$/, "");
    path = (path || "").trim();
    if (!base) {
      return path;
    }
    if (!path || path === "/") {
      return base + "/";
    }
    if (path.charAt(0) !== "/") {
      path = "/" + path;
    }
    return base + path;
  }

  function currentUrl(box) {
    var select = box.querySelector(".link-bench-site-post");
    if (select && select.value !== "0") {
      var option = select.options[select.selectedIndex];
      if (option && option.getAttribute("data-url")) {
        return option.getAttribute("data-url");
      }
    }
    var baseLabel = box.querySelector(".link-bench-base-label");
    if (baseLabel && !baseLabel.hidden) {
      return joinUrl(
        box.querySelector(".link-bench-base").value,
        box.querySelector(".link-bench-path").value
      );
    }
    var field = box.querySelector(".link-bench-new-url");
    return field ? field.value.trim() : "";
  }

  function syncField(box) {
    var field = box.querySelector(".link-bench-new-url");
    var baseLabel = box.querySelector(".link-bench-base-label");
    if (!field) {
      return;
    }
    if (baseLabel && !baseLabel.hidden) {
      field.value = joinUrl(
        box.querySelector(".link-bench-base").value,
        box.querySelector(".link-bench-path").value
      );
    }
  }

  function setActive(box) {
    sessionStorage.setItem(ACTIVE_KEY, box.getAttribute("data-id"));
  }

  function setMark(box, status, detail) {
    var mark = box.querySelector(".link-bench-live-mark");
    var live = box.querySelector(".link-bench-live");
    if (!mark) {
      return;
    }
    mark.className = "dashicons link-bench-live-mark";
    mark.removeAttribute("aria-label");
    if (status === "ok") {
      mark.classList.add("dashicons-yes", "link-bench-ok");
      mark.setAttribute("aria-label", "Loads");
    } else if (status === "broken") {
      mark.classList.add("dashicons-no", "link-bench-broken");
      mark.setAttribute("aria-label", "Does not load");
    } else if (status === "inconclusive") {
      mark.classList.add("dashicons-warning", "link-bench-inconclusive");
      mark.setAttribute("aria-label", "Blocked");
    } else if (status === "checking") {
      mark.classList.add("dashicons-update");
    }
    if (live) {
      live.textContent = detail || "";
    }
  }

  function showQuery(box) {
    var line = box.querySelector(".link-bench-query");
    if (!line) {
      return;
    }
    var text = box.getAttribute("data-web-query") || "";
    line.textContent = text ? "Search will use: " + text : "";
  }

  function showSplit(box, origin, path) {
    box.querySelector(".link-bench-full").hidden = true;
    box.querySelector(".link-bench-base-label").hidden = false;
    box.querySelector(".link-bench-path-label").hidden = false;
    box.querySelector(".link-bench-base").value = origin;
    box.querySelector(".link-bench-path").value = path || "/";
    syncField(box);
  }

  function showFull(box, url) {
    box.querySelector(".link-bench-full").hidden = false;
    box.querySelector(".link-bench-base-label").hidden = true;
    box.querySelector(".link-bench-path-label").hidden = true;
    box.querySelector(".link-bench-new-url").value = url;
  }

  function rememberOrigin(box, url) {
    var oldHost = (box.getAttribute("data-old-host") || "").toLowerCase();
    var origin = originOf(url);
    var nextHost = hostOf(url);
    if (!oldHost || !origin || !nextHost || nextHost === oldHost) {
      return;
    }
    var map = readRemap();
    if (map[oldHost] === origin) {
      return;
    }
    map[oldHost] = origin;
    writeRemap(map);
    document.querySelectorAll(".link-bench-tools").forEach(function (other) {
      if (other === box) {
        return;
      }
      if ((other.getAttribute("data-old-host") || "").toLowerCase() !== oldHost) {
        return;
      }
      suggestChild(other, origin);
    });
  }

  function suggestChild(box, origin) {
    setMark(box, "checking", "Checking the matching path…");
    post("link_bench_child", {
      old_url: box.getAttribute("data-old-url"),
      origin: origin
    }).then(function (payload) {
      if (!payload || !payload.success) {
        setMark(box, "broken", payload && payload.data ? payload.data.message : "The check failed.");
        return;
      }
      var data = payload.data;
      var path = "/";
      if (data.url && data.url.indexOf(origin) === 0) {
        path = data.url.slice(origin.length) || "/";
      }
      showSplit(box, origin, path);
      var detail = data.detail || "";
      if (data.title) {
        detail = detail + " " + data.title;
      }
      setMark(box, data.status, detail);
    }).catch(function () {
      setMark(box, "broken", "The check failed.");
    });
  }

  function probe(box) {
    cleanTyped(box);
    syncField(box);
    var url = currentUrl(box);
    if (!url) {
      setMark(box, "", "");
      return;
    }
    setMark(box, "checking", "Checking.");
    post("link_bench_probe", { url: url }).then(function (payload) {
      if (!payload || !payload.success) {
        setMark(box, "broken", payload && payload.data ? payload.data.message : "The check failed.");
        return;
      }
      var data = payload.data;
      var detail = data.detail || "";
      if (data.title) {
        detail = detail + " " + data.title;
      }
      if (data.url && box.querySelector(".link-bench-base-label").hidden) {
        box.querySelector(".link-bench-new-url").value = data.url;
      }
      setMark(box, data.status, detail);
      if (data.status === "ok") {
        rememberOrigin(box, data.url);
      }
    }).catch(function () {
      setMark(box, "broken", "The check failed.");
    });
  }

  function scheduleProbe(box) {
    var id = box.getAttribute("data-id");
    window.clearTimeout(timers[id]);
    timers[id] = window.setTimeout(function () {
      probe(box);
    }, 700);
  }

  function fillFromOriginal(box) {
    var url = box.getAttribute("data-old-url") || "";
    if (!url) {
      return;
    }
    setActive(box);
    var select = box.querySelector(".link-bench-site-post");
    if (select) {
      select.value = "0";
    }
    showFull(box, url);
    probe(box);
  }

  function openSearch(box) {
    setActive(box);
    var select = box.querySelector(".link-bench-engine");
    var option = select.options[select.selectedIndex];
    var query = option.getAttribute("data-ai") === "1"
      ? box.getAttribute("data-ai-query")
      : box.getAttribute("data-web-query");
    window.open(select.value + encodeURIComponent(query || ""), "_blank", "noopener");
  }

  function showServerMode(modal, on) {
    var server = modal.querySelector(".link-bench-modal-server");
    var frame = modal.querySelector(".link-bench-modal-frame");
    var note = modal.querySelector(".link-bench-modal-note");
    if (server) {
      server.hidden = !on;
    }
    if (frame) {
      frame.hidden = on;
      if (on) {
        frame.src = "about:blank";
      }
    }
    if (note) {
      note.hidden = on;
    }
  }

  function fillMeta(list, rows) {
    list.textContent = "";
    var any = false;
    rows.forEach(function (row) {
      if (!row.value) {
        return;
      }
      any = true;
      var wrap = document.createElement("div");
      var term = document.createElement("dt");
      var detail = document.createElement("dd");
      term.textContent = row.label;
      detail.textContent = row.value;
      wrap.appendChild(term);
      wrap.appendChild(detail);
      list.appendChild(wrap);
    });
    if (!any) {
      var empty = document.createElement("p");
      empty.textContent = "This response had no title, description, site name, or heading.";
      list.appendChild(empty);
    }
  }

  function openServer(id) {
    var modal = document.getElementById("link-bench-modal");
    if (!modal || !id) {
      return;
    }
    var status = modal.querySelector(".link-bench-modal-status");
    var title = modal.querySelector(".link-bench-modal-title");
    var excerpt = modal.querySelector(".link-bench-modal-excerpt");
    var list = modal.querySelector(".lb-meta-list");
    var headers = modal.querySelector(".lb-meta-headers");
    var body = modal.querySelector(".lb-meta-body");
    showServerMode(modal, true);
    status.textContent = "Asking this server to open the stored URL.";
    title.textContent = "";
    excerpt.textContent = "";
    list.textContent = "";
    headers.textContent = "";
    body.textContent = "";
    modal.hidden = false;
    post("link_bench_server", { link_id: id }).then(function (payload) {
      if (!payload || !payload.success) {
        status.textContent = payload && payload.data ? payload.data.message : "The check failed.";
        return;
      }
      var data = payload.data;
      status.textContent = data.why || "";
      title.textContent = data.final || "";
      fillMeta(list, [
        { label: "Title", value: data.title || "" },
        { label: "Description", value: data.description || "" },
        { label: "Site name", value: data.site || "" },
        { label: "Heading", value: data.heading || "" }
      ]);
      var lines = (data.headers || []).map(function (header) {
        return header.name + ": " + header.value;
      });
      headers.textContent = lines.length ? lines.join("\n") : "None of the refusal headers were present.";
      body.textContent = data.excerpt || "The body had no readable text.";
    }).catch(function () {
      status.textContent = "The check failed.";
    });
  }

  function openPreview(box) {
    var url = currentUrl(box);
    var modal = document.getElementById("link-bench-modal");
    if (!url || !modal) {
      return;
    }
    setActive(box);
    showServerMode(modal, false);
    var status = modal.querySelector(".link-bench-modal-status");
    var title = modal.querySelector(".link-bench-modal-title");
    var excerpt = modal.querySelector(".link-bench-modal-excerpt");
    var frame = modal.querySelector(".link-bench-modal-frame");
    status.textContent = "Checking " + url;
    title.textContent = "";
    excerpt.textContent = "";
    frame.src = "about:blank";
    modal.hidden = false;
    post("link_bench_preview", { url: url }).then(function (payload) {
      if (!payload || !payload.success) {
        status.textContent = payload && payload.data ? payload.data.message : "The check failed.";
        return;
      }
      var data = payload.data;
      status.textContent = (data.detail || "") + " " + (data.final || url);
      title.textContent = data.title || "";
      excerpt.textContent = data.excerpt || "";
      frame.src = data.final || url;
      if (data.status === "ok") {
        rememberOrigin(box, data.final || url);
      }
      setMark(box, data.status, (data.detail || "") + (data.title ? " " + data.title : ""));
    }).catch(function () {
      status.textContent = "The check failed.";
    });
  }

  function closeModal() {
    var modal = document.getElementById("link-bench-modal");
    if (!modal) {
      return;
    }
    modal.hidden = true;
    var frame = modal.querySelector(".link-bench-modal-frame");
    if (frame) {
      frame.src = "about:blank";
    }
  }

  function unwrapOnce(url) {
    var parsed;
    try {
      parsed = new URL(url);
    } catch (error) {
      return url;
    }
    var host = parsed.hostname.toLowerCase();
    var google = /(^|\.)google\./.test(host) && parsed.pathname.indexOf("/url") === 0;
    if (google) {
      var target = parsed.searchParams.get("url") || parsed.searchParams.get("q") || parsed.searchParams.get("u");
      if (target && /^https?:\/\//i.test(target)) {
        return target;
      }
    }
    if (host === "duckduckgo.com" || host.slice(-15) === ".duckduckgo.com") {
      var uddg = parsed.searchParams.get("uddg");
      if (uddg && /^https?:\/\//i.test(uddg)) {
        return uddg;
      }
    }
    if (host === "bing.com" || host.slice(-9) === ".bing.com") {
      var coded = parsed.searchParams.get("u") || "";
      if (coded) {
        var raw = coded.replace(/^a1/, "").replace(/-/g, "+").replace(/_/g, "/");
        while (raw.length % 4) {
          raw += "=";
        }
        try {
          var decoded = atob(raw);
          if (/^https?:\/\//i.test(decoded)) {
            return decoded;
          }
        } catch (error) {
          return url;
        }
      }
    }
    return url;
  }

  function unwrapTracking(url) {
    var current = (url || "").trim();
    var guard = 0;
    while (guard < 4) {
      var next = unwrapOnce(current);
      if (!next || next === current) {
        return current;
      }
      current = next;
      guard += 1;
    }
    return current;
  }

  function cleanTyped(box) {
    var field = box.querySelector(".link-bench-new-url");
    var full = box.querySelector(".link-bench-full");
    if (!field || (full && full.hidden)) {
      return;
    }
    var clean = unwrapTracking(field.value);
    if (clean && clean !== field.value.trim()) {
      field.value = clean;
    }
  }

  function applyCapture(url) {
    var id = sessionStorage.getItem(ACTIVE_KEY);
    if (!id || !url) {
      return;
    }
    var box = document.querySelector('.link-bench-tools[data-id="' + id + '"]');
    if (!box) {
      return;
    }
    var select = box.querySelector(".link-bench-site-post");
    if (select) {
      select.value = "0";
    }
    showFull(box, unwrapTracking(url));
    probe(box);
    box.scrollIntoView({ block: "center" });
  }

  function shorterAddresses(url) {
    var parsed;
    try {
      parsed = new URL(url);
    } catch (error) {
      return [];
    }
    var segs = parsed.pathname.split("/").filter(Boolean);
    var origin = parsed.protocol + "//" + parsed.host;
    var list = [];
    var index;
    for (index = segs.length - 1; index >= 0; index -= 1) {
      var path = index ? "/" + segs.slice(0, index).join("/") + "/" : "/";
      list.push(origin + path);
    }
    return list;
  }

  function stepLine(step) {
    var line = step.url || "";
    if (step.detail) {
      line += ": " + step.detail;
    }
    if (step.status === "ok" && step.final && step.final.replace(/\/+$/, "") !== String(step.url || "").replace(/\/+$/, "")) {
      line += " Loaded " + step.final + ".";
    }
    return line;
  }

  function fillStep(li, step) {
    var icon = "dashicons-no";
    var tone = "link-bench-broken";
    if (step.status === "ok") {
      icon = "dashicons-yes";
      tone = "link-bench-ok";
    } else if (step.status === "inconclusive") {
      icon = "dashicons-warning";
      tone = "link-bench-inconclusive";
    } else if (step.status === "checking") {
      icon = "dashicons-update";
      tone = "link-bench-unchecked";
    }
    li.style.margin = "2px 0";
    li.textContent = "";
    var mark = document.createElement("span");
    mark.className = "dashicons link-bench-mark " + icon + " " + tone;
    mark.setAttribute("aria-hidden", "true");
    li.appendChild(mark);
    li.appendChild(document.createTextNode(" " + stepLine(step)));
  }

  function walkBox(box) {
    var list = box.querySelector(".link-bench-steps");
    var addresses = shorterAddresses(box.getAttribute("data-old-url") || "");
    var done = [];
    var index = 0;
    if (list) {
      list.textContent = "";
    }
    return new Promise(function (resolve) {
      function finish() {
        post("link_bench_parent_save", {
          link_id: box.getAttribute("data-id"),
          steps: JSON.stringify(done)
        }).then(function (payload) {
          if (payload && payload.success) {
            box.setAttribute("data-web-query", payload.data.web || "");
            box.setAttribute("data-ai-query", payload.data.ai || "");
            box.setAttribute("data-parent-known", "1");
            showQuery(box);
          }
          resolve();
        }).catch(function () {
          resolve();
        });
      }
      function one() {
        if (!list || index >= addresses.length) {
          finish();
          return;
        }
        var url = addresses[index];
        index += 1;
        var li = document.createElement("li");
        fillStep(li, { url: url, status: "checking", detail: "Checking." });
        list.appendChild(li);
        post("link_bench_probe", { url: url }).then(function (payload) {
          var step = {
            url: url,
            status: "broken",
            detail: "The check failed.",
            final: url
          };
          if (payload && payload.success) {
            step.status = payload.data.status;
            step.detail = payload.data.detail || "";
            step.final = payload.data.url || url;
          }
          done.push(step);
          fillStep(li, step);
          if (step.status === "ok") {
            finish();
            return;
          }
          one();
        }).catch(function () {
          var failed = { url: url, status: "broken", detail: "The check failed.", final: url };
          done.push(failed);
          fillStep(li, failed);
          one();
        });
      }
      one();
    });
  }

  function queueParents() {
    var pending = Array.prototype.slice.call(
      document.querySelectorAll('.link-bench-tools[data-parent-known="0"]')
    );
    function next() {
      var box = pending.shift();
      if (!box) {
        return;
      }
      walkBox(box).then(next);
    }
    next();
  }

  document.querySelectorAll(".lb-server").forEach(function (button) {
    button.addEventListener("click", function () {
      openServer(button.getAttribute("data-id"));
    });
  });

  document.querySelectorAll(".link-bench-tools").forEach(function (box) {
    showQuery(box);
    var search = box.querySelector(".link-bench-search");
    if (search) {
      search.addEventListener("click", function () {
        openSearch(box);
      });
    }
    var fill = box.querySelector(".link-bench-fill");
    if (fill) {
      fill.addEventListener("click", function () {
        fillFromOriginal(box);
      });
    }
    var preview = box.querySelector(".link-bench-preview");
    if (preview) {
      preview.addEventListener("click", function () {
        openPreview(box);
      });
    }
    var field = box.querySelector(".link-bench-new-url");
    if (field) {
      field.addEventListener("input", function () {
        setActive(box);
        cleanTyped(box);
        scheduleProbe(box);
      });
      field.addEventListener("focus", function () {
        setActive(box);
      });
    }
    ["link-bench-base", "link-bench-path"].forEach(function (className) {
      var input = box.querySelector("." + className);
      if (!input) {
        return;
      }
      input.addEventListener("input", function () {
        setActive(box);
        syncField(box);
        scheduleProbe(box);
      });
    });
    var select = box.querySelector(".link-bench-site-post");
    if (select) {
      select.addEventListener("change", function () {
        setActive(box);
        var option = select.options[select.selectedIndex];
        var url = option ? option.getAttribute("data-url") : "";
        if (url) {
          showFull(box, url);
          probe(box);
        }
      });
    }
    var form = box.querySelector("form");
    if (form) {
      form.addEventListener("submit", function () {
        syncField(box);
      });
    }
    var mapped = readRemap()[(box.getAttribute("data-old-host") || "").toLowerCase()];
    if (mapped) {
      suggestChild(box, mapped);
    }
  });

  var modal = document.getElementById("link-bench-modal");
  if (modal) {
    modal.addEventListener("click", function (event) {
      if (event.target === modal) {
        closeModal();
      }
    });
    var close = modal.querySelector(".link-bench-modal-close");
    if (close) {
      close.addEventListener("click", closeModal);
    }
  }
  document.addEventListener("keydown", function (event) {
    if (event.key === "Escape") {
      closeModal();
    }
  });

  window.addEventListener("storage", function (event) {
    if (event.key === "linkBenchCapture") {
      applyCapture(event.newValue || "");
    }
  });

  document.addEventListener("paste", function (event) {
    var target = event.target;
    if (target && (target.tagName === "INPUT" || target.tagName === "TEXTAREA")) {
      return;
    }
    var text = "";
    if (event.clipboardData) {
      text = (event.clipboardData.getData("text") || "").trim();
    }
    text = unwrapTracking(text);
    if (!/^https?:\/\//i.test(text)) {
      return;
    }
    event.preventDefault();
    applyCapture(text);
  });

  queueParents();
  watchCodeFilters();

  function watchCodeFilters() {
    var scroll = document.querySelector(".lb-filter-scroll");
    var left = document.querySelector(".lb-filter-more-left");
    var right = document.querySelector(".lb-filter-more-right");
    if (!scroll || !left || !right) {
      return;
    }
    function mark() {
      var hiddenLeft = scroll.scrollLeft > 4;
      var hiddenRight = scroll.scrollLeft + scroll.clientWidth < scroll.scrollWidth - 4;
      left.hidden = !hiddenLeft;
      right.hidden = !hiddenRight;
      scroll.classList.toggle("has-more-left", hiddenLeft);
      scroll.classList.toggle("has-more-right", hiddenRight);
    }
    scroll.addEventListener("scroll", mark);
    window.addEventListener("resize", mark);
    mark();
  }
})();
