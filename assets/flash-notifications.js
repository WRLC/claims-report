(() => {
  document.querySelectorAll(".flash:not(.error):not(.public-latest-result)").forEach((notice) => {
    window.setTimeout(() => {
      if (notice.matches(":focus-within")) return;
      notice.classList.add("is-dismissing");
      window.setTimeout(() => notice.remove(), 260);
    }, 5000);
  });
})();
