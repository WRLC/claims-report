(() => {
  const url = document.currentScript?.dataset.statusUrl;
  const line = document.querySelector("#live-alma-item-status");
  const card = document.querySelector("#alma-search-hint");
  if (!url || !line) return;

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
      const rawDate = String(status.checkin_date);
      const date = /^\d{4}-\d{2}-\d{2}$/.test(rawDate)
        ? new Date(`${rawDate}T00:00:00`)
        : new Date(rawDate);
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
    update("library", hint.library || "Not supplied by Alma");
    const locationLabel = card.querySelector("[data-alma-location-label]");
    if (locationLabel) locationLabel.textContent = hint.location_label || "Shelving location";
    update("location", hint.location || "Not supplied by Alma");
    update("call", hint.call_number || "Not supplied by Alma");
    callNumber = hint.call_number || "";
    if (copy) copy.hidden = !callNumber;
  }

  async function check() {
    if (busy) return;
    busy = true;
    if (card) card.setAttribute("aria-busy","true");
    try {
      const response = await fetch(url, {credentials:"same-origin",cache:"no-store",headers:{Accept:"application/json"}});
      const result = await response.json();
      if (!response.ok || !result.ok || !result.data) throw new Error("Alma status unavailable");
      renderHeader(result.data);
      renderCard(result.data.search_hint);
    } catch {
      renderHeader({label:"Unable to verify item status"});
      renderCard();
    } finally {
      if (card) card.setAttribute("aria-busy","false");
      busy = false;
    }
  }

  copy?.addEventListener("click", async () => {
    if (!callNumber) return;
    try {
      await navigator.clipboard.writeText(callNumber);
      update("announcement","Call number copied.");
      copy.title = "Call number copied";
      window.setTimeout(() => { copy.title = "Copy call number"; }, 1800);
    } catch {
      update("announcement","Clipboard unavailable. You can select and copy the call number.");
    }
  });
  void check();
})();
