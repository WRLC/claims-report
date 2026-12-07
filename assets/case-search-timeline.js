(() => {
  const timelineSelector = ".case-search-area";
  let activeRequest = null;

  const loadStep = async (url, addHistory) => {
    if (activeRequest) activeRequest.abort();
    const controller = new AbortController();
    activeRequest = controller;
    const current = document.querySelector(timelineSelector);
    if (!current) return;

    const scrollX = window.scrollX;
    const scrollY = window.scrollY;
    current.setAttribute("aria-busy", "true");
    try {
      const requestUrl = new URL(url, window.location.href);
      requestUrl.hash = "";
      const response = await fetch(requestUrl, {
        credentials: "same-origin",
        headers: { "X-Requested-With": "XMLHttpRequest" },
        signal: controller.signal,
      });
      if (!response.ok) throw new Error("Could not load the selected search step.");
      const html = await response.text();
      const parsed = new DOMParser().parseFromString(html, "text/html");
      const replacement = parsed.querySelector(timelineSelector);
      const latest = document.querySelector(timelineSelector);
      if (!replacement || !latest) throw new Error("The selected search step was not returned.");

      const shouldRestoreFocus = latest.contains(document.activeElement);
      latest.replaceWith(replacement);
      if (addHistory) history.pushState({ caseSearchTimeline: true }, "", requestUrl);
      if (shouldRestoreFocus) {
        const selectedLink = replacement.querySelector('.case-rail-step[aria-current="location"] a');
        if (selectedLink) selectedLink.focus({ preventScroll: true });
      }
      requestAnimationFrame(() => window.scrollTo({ left: scrollX, top: scrollY, behavior: "auto" }));
    } catch (error) {
      if (error.name !== "AbortError") window.location.assign(url);
    } finally {
      if (activeRequest === controller) activeRequest = null;
    }
  };

  document.addEventListener("click", (event) => {
    const link = event.target.closest(`${timelineSelector} .case-search-rail a`);
    if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    loadStep(link.href, true);
  });

  window.addEventListener("popstate", () => {
    if (document.querySelector(timelineSelector)) loadStep(window.location.href, false);
  });
})();
