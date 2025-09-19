(function(){
  console.log("[career-suggest] script loaded");

  const inputSelector = "[name='location']";
  const sectorSelector = "select[name='sector_cat']";
  const popupId = "career-suggest-popup";
  const endpoint = (window.CareerSuggestCfg && CareerSuggestCfg.endpoint) || "";
  const nonce = (window.CareerSuggestCfg && CareerSuggestCfg.nonce) || "";
  const limit = 5;

  console.log("[career-suggest] endpoint:", endpoint);

  function ensurePopup() {
    let popup = document.getElementById(popupId);
    if (popup) return popup;
    popup = document.createElement("div");
    popup.id = popupId;
    popup.className = "career-suggest-popup";
    document.body.appendChild(popup);
    console.log("[career-suggest] popup created");
    return popup;
  }

  async function fetchSuggestions(query, requestedType) {
    console.log("[career-suggest] fetching for:", query);
    if (!endpoint) return [];
    try {
      const url = new URL(endpoint);
      url.searchParams.set("q", query);
      url.searchParams.set("limit", String(limit));
      if (requestedType) url.searchParams.set("type", requestedType);
      const res = await fetch(url.toString(), { headers: { "X-WP-Nonce": nonce } });
      console.log("[career-suggest] response status:", res.status);
      const json = await res.json();
      console.log("[career-suggest] response json:", json);
      return json;
    } catch (err) {
      console.error("[career-suggest] fetch error:", err);
      return [];
    }
  }

  function showPopup(anchor) {
    const popup = ensurePopup();
    const rect = anchor.getBoundingClientRect();
    popup.style.left = window.scrollX + rect.left + "px";
    popup.style.top = window.scrollY + rect.bottom + 4 + "px";
    popup.style.width = rect.width + "px";
    popup.style.display = "block";
  }

  function hidePopup() {
    const popup = document.getElementById(popupId);
    if (popup) popup.style.display = "none";
  }

  function renderSuggestions(anchor, suggestions) {
    console.log("[career-suggest] rendering suggestions:", suggestions);
    const popup = ensurePopup();
    if (!suggestions || !suggestions.length) {
      hidePopup();
      return;
    }
    popup.innerHTML = "";
    const list = document.createElement("ul");
    list.className = "career-suggest-list";
    suggestions.forEach(s => {
      const item = document.createElement("li");
      item.className = "career-suggest-item";
      item.textContent = s.value;
      item.addEventListener("mousedown", e => {
        e.preventDefault();
        anchor.value = s.value;
        anchor.dataset.kind = s.kind || "";
        anchor.dataset.regionName = s.regionName || "";
        hidePopup();
      });
      list.appendChild(item);
    });
    popup.appendChild(list);
    showPopup(anchor);
  }

  function debounce(fn, ms) {
    let timer = null;
    return function(...args) {
      clearTimeout(timer);
      timer = setTimeout(() => fn.apply(this, args), ms);
    };
  }

  function equalsLoose(a, b) {
    return String(a).localeCompare(String(b), undefined, { sensitivity: "base" }) === 0;
  }

  async function resolveSelection(input) {
    const rawValue = input.value.trim();
    const cachedKind = input.dataset.kind || "";
    const cachedRegionName = input.dataset.regionName || "";
    if (!rawValue) return { value: "", kind: "", regionName: "" };
    if (cachedKind) return { value: rawValue, kind: cachedKind, regionName: cachedRegionName };
    const results = await fetchSuggestions(rawValue);
    if (!results.length) return { value: rawValue, kind: "", regionName: "" };
    const exact = results.find(r => equalsLoose(r.value, rawValue)) || results[0];
    return { value: rawValue, kind: String(exact.kind || ""), regionName: String(exact.regionName || "") };
  }

  function readSectorCatValue(form) {
    const select = form.querySelector(sectorSelector);
    if (!select) return "";
    if (select.multiple) {
      const values = Array.from(select.selectedOptions).map(o => String(o.value || "").trim()).filter(v => v.length > 0);
      return values.join(",");
    }
    const single = String(select.value || "").trim();
    return single.length > 0 ? single : "";
  }

  function buildRedirectUrl(params) {
    const baseUrl = "https://maimoutech.gr/psachno-techniko/";
    const url = new URL(baseUrl);
    url.searchParams.set("ajax_filter", "true");
    url.searchParams.set("per-page", "100");
    url.searchParams.set("sort-by", "recent");
    Object.entries(params).forEach(([k, v]) => { if (v) url.searchParams.set(k, v); });
    return url.toString();
  }

  document.addEventListener("DOMContentLoaded", function() {
    console.log("[career-suggest] DOM ready");
    const input = document.querySelector(inputSelector);
    console.log("[career-suggest] input found?", !!input);
    if (!input) return;
    input.setAttribute("autocomplete", "off");

    const form = input.closest("form");
    if (form) {
      form.addEventListener("submit", async function(event) {
        event.preventDefault();
        const sectorCatValue = readSectorCatValue(form);
        const selection = await resolveSelection(input);
        const hasLocation = !!selection.value;
        const hasSectorCat = !!sectorCatValue;
        if (!hasLocation && !hasSectorCat) return;

        const redirectParams = {};
        if (hasLocation) {
          if (selection.kind === "region") redirectParams["location_location2"] = selection.value;
          else redirectParams["location_location3"] = selection.value;
        }
        if (hasSectorCat) redirectParams["sector_cat"] = sectorCatValue;

        window.location.href = buildRedirectUrl(redirectParams);
      });
    }

    const handler = debounce(async function() {
      const query = input.value.trim();
      console.log("[career-suggest] key input:", query);
      if (query.length < 2) {
        hidePopup();
        return;
      }
      const suggestions = await fetchSuggestions(query);
      renderSuggestions(input, suggestions);
    }, 200);

    input.addEventListener("input", handler);
    input.addEventListener("focus", handler);

    document.addEventListener("mousedown", function(event) {
      const popup = document.getElementById(popupId);
      if (!popup) return;
      const clickedInsidePopup = popup.contains(event.target);
      const clickedInput = event.target === input;
      if (!clickedInsidePopup && !clickedInput) hidePopup();
    });

    document.addEventListener("keydown", function(event) {
      if (event.key === "Escape") hidePopup();
    });

    window.addEventListener("scroll", function() {
      hidePopup();
    }, true);

    window.addEventListener("resize", function() {
      hidePopup();
    });
  });
})();
