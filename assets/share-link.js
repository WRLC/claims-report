document.addEventListener("click", async event => {
  const button = event.target.closest("[data-copy-share-link]");
  if (!button) return;

  const url = button.dataset.copyShareLink;
  const status = button.parentElement.querySelector(".copy-share-status");
  button.dataset.originalTitle ||= button.title;
  try {
    if (navigator.clipboard && window.isSecureContext) {
      await navigator.clipboard.writeText(url);
    } else {
      const field = document.createElement("textarea");
      field.value = url;
      field.style.position = "fixed";
      field.style.opacity = "0";
      document.body.append(field);
      field.select();
      const copied = document.execCommand("copy");
      field.remove();
      if (!copied) throw new Error("Copy failed");
    }
    button.title = "Permalink copied";
    if (status) status.textContent = "Link copied";
    window.setTimeout(() => {
      button.title = button.dataset.originalTitle;
      if (status) status.textContent = "";
    }, 2200);
  } catch {
    if (status) status.textContent = "Could not copy link";
  }
});
