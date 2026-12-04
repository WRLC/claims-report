document.addEventListener("click", async event => {
  const button = event.target.closest("[data-copy-share-link]");
  if (!button) return;

  const url = button.dataset.copyShareLink;
  const status = button.parentElement.querySelector(".copy-share-status");
  button.dataset.originalTitle ||= button.title;
  let toast = document.getElementById("share-link-toast");
  if (!toast) {
    toast = document.createElement("div");
    toast.id = "share-link-toast";
    toast.className = "share-link-toast";
    toast.setAttribute("role", "status");
    toast.setAttribute("aria-live", "polite");
    document.body.append(toast);
  }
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
    toast.textContent = "Copied to clipboard";
    toast.classList.add("visible");
    if (status) status.textContent = "Link copied";
    window.setTimeout(() => {
      button.title = button.dataset.originalTitle;
      if (status) status.textContent = "";
      toast.classList.remove("visible");
    }, 2200);
  } catch {
    toast.textContent = "Could not copy permalink";
    toast.classList.add("visible");
    if (status) status.textContent = "Could not copy link";
    window.setTimeout(() => toast.classList.remove("visible"), 2200);
  }
});
