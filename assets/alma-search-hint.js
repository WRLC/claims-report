(() => {
  const url = document.currentScript?.dataset.statusUrl;
  const line = document.querySelector("#live-alma-item-status");
  const card = document.querySelector("#alma-search-hint");
  if (!url || !line) return;

  const refresh = card?.querySelector("[data-alma-refresh]");
  const copy = card?.querySelector("[data-alma-copy]");
  const update = (name, text) => {
    const node = card?.querySelector(`[data-alma-${name}]`);
    if (node) node.textContent = text;
  };
  let callNumber = "";
  let busy = false;

  function renderHeader(status) {
    const allowed = ["checked_in", "checked_out", "checked_out_other_patron", "missing"];
    const state = allowed.includes(status.state) ? status.state.replaceAll("_", "-") : "unknown";
    line.classList.remove("muted", "checked-in", "checked-out", "checked-out-other-patron", "missing");
    line.classList.add(state === "unknown" ? "muted" : state);
    const mark = document.createElement("span");
    mark.className = `alma-status-dot ${state}`;
    mark.setAttribute("aria-hidden", "true");
    let label = status.label || status.message || "Status unavailable";
    if (status.state === "checked_in" && status.checkin_date) {
      const date = new Date(status.checkin_date);
      label += " · " + (Number.isNaN(date.getTime()) ? status.checkin_date : date.toLocaleDateString());
    }
    if (status.state === "checked_out_other_patron" && status.other_patron) {
      const patron = status.other_patron;
      const details = [patron.barcode_or_id && "Patron barcode/ID: " + patron.barcode_or_id, patron.institution && "Institution: " + patron.institution].filter(Boolean);
      if (details.length) label += " · " + details.join(" · ");
    }
    line.replaceChildren(mark, document.createTextNode("Live Alma item check · " + label));
  }

  function renderCard(hint = {}) {
    if (!card) return;
    const alert = card.querySelector("[data-alma-state]");
    alert.dataset.almaState = ["transit","hold","missing","loan","shelf","review"].includes(hint.state) ? hint.state : "unavailable";
    update("label", hint.label || "Alma information unavailable");
    update("cue", hint.cue || "Use the case details to plan the search. You can try refreshing Alma.");
    update("library", hint.library || "Not supplied by Alma");
    update("location-label", hint.location_label || "Shelving location");
    update("location", hint.location || "Not supplied by Alma");
    update("call", hint.call_number || "Not supplied by Alma");
    callNumber = hint.call_number || "";
    copy.hidden = !callNumber;
    const checked = hint.checked_at ? new Date(hint.checked_at) : null;
    update("time", checked && !Number.isNaN(checked.getTime()) ? "Alma checked " + new Intl.DateTimeFormat(undefined, {dateStyle:"short",timeStyle:"short"}).format(checked) : "No Alma check confirmed");
  }

  async function check(userRequested = false) {
    if (busy) return;
    busy = true;
    if (refresh) refresh.disabled = true;
    if (card) card.setAttribute("aria-busy","true");
    if (userRequested) update("announcement", "Refreshing Alma…");
    try {
      const response = await fetch(url, {credentials:"same-origin",cache:"no-store",headers:{Accept:"application/json"}});
      const result = await response.json();
      if (!response.ok || !result.ok || !result.data) throw new Error("Alma status unavailable");
      renderHeader(result.data);
      renderCard(result.data.search_hint);
      if (userRequested) update("announcement", result.data.search_hint?.state === "unavailable" ? "Alma did not return item information." : "Alma information refreshed.");
    } catch {
      renderHeader({label:"Unable to verify item status"});
      renderCard();
      if (userRequested) update("announcement","Could not refresh Alma. No previous status is shown as current.");
    } finally {
      if (card) card.setAttribute("aria-busy","false");
      if (refresh) refresh.disabled = false;
      busy = false;
    }
  }

  refresh?.addEventListener("click", () => void check(true));
  copy?.addEventListener("click", async () => {
    if (!callNumber) return;
    try {
      await navigator.clipboard.writeText(callNumber);
      update("announcement","Call number copied.");
    } catch {
      update("announcement","Clipboard unavailable. You can select and copy the call number.");
    }
  });
  void check();
})();
