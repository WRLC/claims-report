(() => {
  const table = document.querySelector("table.claims-queue");
  const body = table?.tBodies[0];
  const headers = Array.from(table?.tHead?.rows[0]?.cells || []);
  if (!body || !headers.length || !body.rows[0] || body.rows[0].cells.length !== headers.length) return;

  const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: "base" });
  const value = (row, column) => row.cells[column].textContent.trim().replace(/\s+/g, " ");
  let sortedColumn = headers.findIndex((header) => header.hasAttribute("aria-sort"));
  let direction = headers[sortedColumn]?.getAttribute("aria-sort") === "descending" ? -1 : 1;

  const sortBy = (column) => {
    direction = sortedColumn === column ? -direction : column === 8 ? -1 : 1;
    sortedColumn = column;
    const rows = Array.from(body.rows);
    rows.sort((left, right) => {
      if (column === 6) {
        const a = left.cells[column].dataset;
        const b = right.cells[column].dataset;
        const aEmpty = a.queuePriority === "2";
        const bEmpty = b.queuePriority === "2";
        if (aEmpty !== bEmpty) return aEmpty ? 1 : -1;
        return direction * (Number(a.queuePriority) - Number(b.queuePriority) || collator.compare(a.due, b.due));
      }
      if (column === 8) {
        return direction * collator.compare(left.cells[column].dataset.updated, right.cells[column].dataset.updated);
      }
      return direction * collator.compare(value(left, column), value(right, column));
    });
    rows.forEach((row) => body.appendChild(row));
    headers.forEach((header, index) => {
      if (index === column) header.setAttribute("aria-sort", direction === 1 ? "ascending" : "descending");
      else header.removeAttribute("aria-sort");
    });
  };

  headers.forEach((header, column) => {
    const label = header.textContent.trim();
    const toggle = document.createElement("button");
    toggle.type = "button";
    toggle.className = "claims-sort-control";
    toggle.textContent = label;
    toggle.setAttribute("aria-label", "Sort by " + label);
    toggle.addEventListener("click", () => sortBy(column));
    header.replaceChildren(toggle);
  });
})();
