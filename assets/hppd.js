/* assets/hppd-admin.js */
(function () {
  "use strict";

  // ---- Config --------------------------------------------------------------
  const cfg = (() => {
    const L = (window.hppdAdmin || {});
    const ajax = L.ajaxUrl || window.ajaxurl || "/wp-admin/admin-ajax.php";
    // pid: спробуємо взяти з localized, інакше з #post_ID (класичний редактор товару)
    let pid = parseInt(L.pid || 0, 10);
    if (!pid) {
      const hid = document.getElementById("post_ID");
      if (hid && hid.value) pid = parseInt(hid.value, 10) || 0;
    }
    const nonce = L.nonce || ""; // ОБОВʼЯЗКОВО локалізуйте це у PHP
    return { ajax, pid, nonce };
  })();

  // Маленькі утиліти
  const $ = (s, r = document) => r.querySelector(s);
  const on = (el, ev, cb, opt) => el && el.addEventListener(ev, cb, opt);
  const htmlEscape = (s) =>
    String(s).replace(/[&<>\"']/g, (m) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[m]));
  const toParams = (obj) => new URLSearchParams(obj).toString();

  // Без nonce далеко не поїдемо
  function guardNonce() {
    if (!cfg.nonce) {
      console.warn("[hppd] Missing nonce. Localize it via wp_localize_script.");
      return false;
    }
    return true;
  }

  // ---- Usage tab (tokens) --------------------------------------------------
  (function tokensBlock() {
    const el = $("#hppd-tokens-value");
    const btn = $("#hppd-refresh-tokens");
    if (!el || !btn) return;

    const refresh = () => {
      el.textContent = "…";
      fetch(cfg.ajax, {
        method: "POST",
        headers: { "Content-Type": "application/x-www-form-urlencoded" },
        body: toParams({ action: "hppd_usage_tokens", _ajax_nonce: cfg.nonce }),
        credentials: "same-origin",
      })
        .then((r) => r.json().catch(() => null))
        .then((res) => {
          if (res && res.success) el.textContent = String(res.data.tokens);
          else {
            el.textContent = "—";
            alert((res && res.data && res.data.message) ? res.data.message : "Error");
          }
        })
        .catch(() => (el.textContent = "—"));
    };

    on(btn, "click", (e) => {
      e.preventDefault();
      if (!guardNonce()) return;
      refresh();
    });
  })();

  // ---- Metabox: search + suggest + download -------------------------------
  (function remoteSearchAndDownload() {
    const q = $("#hppd-remote-search");
    const box = $("#hppd-remote-suggest");
    const chosen = $("#hppd-selected-product-id");
    const btn = $("#hppd-download-btn");
    const status = $("#hppd-download-status");

    if (!q || !box || !chosen) return;

    // Дебаунс
    let timer = null;
    let lastQuery = "";
    let inflight = null; // AbortController для конкурентних запитів

    function clearSuggest() {
      box.style.display = "none";
      box.innerHTML = "";
    }

    function renderSuggest(items) {
      if (!Array.isArray(items) || items.length === 0) {
        clearSuggest();
        return;
      }
      const html = items
        .map(
          (it) =>
            `<div class="hppd-suggest-item" data-id="${it.id}" title="${htmlEscape(it.text)}">${htmlEscape(
              it.text
            )}</div><a href="${it.href}" target="_blank" rel="noopener"><span class="prv_btn">Preview</span></a>`
        )
        .join("");
      box.innerHTML = html;
      box.style.display = "grid";
    }

    function search(val) {
      if (!guardNonce()) return;
      if (val.length < 2) {
        clearSuggest();
        return;
      }
      // убиваємо попередній запит, якщо ще не завершився
      if (inflight) inflight.abort();
      inflight = new AbortController();

      const body = {
        action: "hppd_remote_search",
        _ajax_nonce: cfg.nonce,
        q: val,
        current_pid: cfg.pid,
      };

      fetch(cfg.ajax, {
        method: "POST",
        headers: { "Content-Type": "application/x-www-form-urlencoded" },
        body: toParams(body),
        signal: inflight.signal,
        credentials: "same-origin",
      })
        .then(async (r) => {
          // admin-ajax повертає "0" при невірному nonce — це не JSON
          const text = await r.text();
          try {
            return JSON.parse(text);
          } catch (_) {
            if (text.trim() === "0") throw new Error("Nonce failed (0).");
            throw new Error("Bad JSON from server.");
          }
        })
        .then((data) => {
          if (val !== lastQuery) return; // користувач уже ввів інше
          renderSuggest(data);
        })
        .catch((e) => {
          console.warn("[hppd] search error:", e.message || e);
          clearSuggest();
        });
    }

    on(q, "input", () => {
      const val = q.value.trim();
      chosen.value = "0";
      lastQuery = val;
      if (timer) clearTimeout(timer);
      // 350–500 мс комфортніше, ніж 2000 мс
      timer = setTimeout(() => search(val), 400);
    });

    // Вибір із списку
    on(box, "click", (e) => {
      const el = e.target.closest(".hppd-suggest-item");
      if (!el) return;
      chosen.value = el.getAttribute("data-id") || "0";
      q.value = el.textContent || "";
      clearSuggest();
    });

    // Клік поза — закриваємо
    on(document, "click", (e) => {
      if (!box.contains(e.target) && e.target !== q) clearSuggest();
    });

    // Відправка "Download"
    if (btn && status) {
      on(btn, "click", () => {
        if (!guardNonce()) return;
        status.className = "hppd-status";
        status.textContent = "Sending request…";

        const payload = {
          action: "hppd_remote_download",
          _ajax_nonce: cfg.nonce,
          current_pid: cfg.pid,
          selected_product_id: (chosen.value || "0"),
          selected_query: (q.value || ""),
          flag_short_desc: $("#hppd-flag-short")?.checked ? 1 : 0,
          flag_specs: $("#hppd-flag-specs")?.checked ? 1 : 0,
          flag_thumbs: $("#hppd-flag-thumbs")?.checked ? 1 : 0,
        };

        btn.disabled = true;
        fetch(cfg.ajax, {
          method: "POST",
          headers: { "Content-Type": "application/x-www-form-urlencoded" },
          body: toParams(payload),
          credentials: "same-origin",
        })
          .then(async (r) => {
            const text = await r.text();
            try {
              return JSON.parse(text);
            } catch {
              if (text.trim() === "0") throw new Error("Nonce failed (0).");
              throw new Error("Bad JSON from server.");
            }
          })
          .then((res) => {
            btn.disabled = false;
            if (res && res.success) {
              status.className = "hppd-status ok";
              status.innerHTML =
                (res.data && res.data.message) ||
                "Request accepted. Description will update after processing.";
            } else {
              const m =
                (res && res.data && res.data.message) ||
                "Error sending request.";
              status.className = "hppd-status err";
              status.textContent = m;
            }
          })
          .catch((e) => {
            btn.disabled = false;
            status.className = "hppd-status err";
            status.textContent =
              e && e.message ? e.message : "Could not connect to service.";
          });
      });
    }
  })();
})();
