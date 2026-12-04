(() => {
  const node = document.getElementById("dashboard-data");
  if (!node) return;
  const data = JSON.parse(node.textContent);
  const ns = "http://www.w3.org/2000/svg";
  const palette = ["#19838c", "#e2a441", "#5579a8", "#43a577", "#bf6873", "#886cb0"];
  const svg = (name, attrs = {}) => {
    const el = document.createElementNS(ns, name);
    Object.entries(attrs).forEach(([key, value]) => el.setAttribute(key, value));
    return el;
  };
  const title = (el, text) => { const t = svg("title"); t.textContent = text; el.appendChild(t); };
  const number = (n) => Number(n || 0).toLocaleString();

  function trendChart() {
    const host = document.getElementById("trend-chart");
    const rows = data.trend || [];
    const width = 640, height = 250, left = 40, right = 14, top = 12, bottom = 34;
    const chart = svg("svg", { viewBox: `0 0 ${width} ${height}`, role: "img", "aria-label": "Created cases trend" });
    const values = rows.map((r) => Number(r.value));
    const max = Math.max(1, ...values);
    for (let i = 0; i <= 4; i++) {
      const y = top + (height - top - bottom) * i / 4;
      chart.appendChild(svg("line", { x1: left, y1: y, x2: width - right, y2: y, class: "chart-grid-line" }));
      const label = svg("text", { x: left - 8, y: y + 4, "text-anchor": "end", class: "chart-axis-label" });
      label.textContent = Math.round(max * (4 - i) / 4); chart.appendChild(label);
    }
    if (!rows.length) {
      const empty = svg("text", { x: width / 2, y: height / 2, "text-anchor": "middle", class: "chart-axis-label" });
      empty.textContent = "No cases in this period"; chart.appendChild(empty); host.appendChild(chart); return;
    }
    const x = (i) => left + (rows.length === 1 ? (width - left - right) / 2 : i * (width - left - right) / (rows.length - 1));
    const y = (v) => height - bottom - (Number(v) / max) * (height - top - bottom);
    const points = rows.map((r, i) => [x(i), y(r.value)]);
    const linePath = points.map((p, i) => `${i ? "L" : "M"}${p[0]},${p[1]}`).join(" ");
    const fill = svg("defs"); const grad = svg("linearGradient", { id: "trendFill", x1: "0", x2: "0", y1: "0", y2: "1" });
    grad.appendChild(svg("stop", { offset: "0%", "stop-color": "#19838c", "stop-opacity": ".22" })); grad.appendChild(svg("stop", { offset: "100%", "stop-color": "#19838c", "stop-opacity": "0" })); fill.appendChild(grad); chart.appendChild(fill);
    chart.appendChild(svg("path", { d: `${linePath} L${points.at(-1)[0]},${height-bottom} L${points[0][0]},${height-bottom} Z`, class: "chart-area" }));
    chart.appendChild(svg("path", { d: linePath, class: "chart-line" }));
    points.forEach(([px, py], i) => { const c = svg("circle", { cx: px, cy: py, r: 4, class: "chart-point" }); title(c, `${rows[i].bucket}: ${number(rows[i].value)} cases`); chart.appendChild(c); });
    const step = Math.max(1, Math.ceil(rows.length / 6));
    rows.forEach((r, i) => { if (i % step !== 0 && i !== rows.length - 1) return; const label = svg("text", { x: x(i), y: height - 9, "text-anchor": "middle", class: "chart-axis-label" }); const date = new Date(`${r.bucket}T00:00:00Z`); label.textContent = Number.isNaN(date.valueOf()) ? r.bucket : date.toLocaleDateString(undefined, { month: "short", day: data.period === "30" ? "numeric" : undefined, timeZone: "UTC" }); chart.appendChild(label); });
    host.appendChild(chart);
  }

  function outcomeChart() {
    const host = document.getElementById("outcome-chart"), legend = document.getElementById("outcome-legend");
    const rows = data.outcomes || []; const total = rows.reduce((s, r) => s + Number(r.value), 0);
    const chart = svg("svg", { viewBox: "0 0 220 220", role: "img", "aria-label": "Case status distribution" });
    if (!total) { const t = svg("text", { x: 110, y: 112, class: "chart-axis-label", "text-anchor": "middle" }); t.textContent = "No data"; chart.appendChild(t); host.appendChild(chart); return; }
    let angle = -Math.PI / 2;
    rows.forEach((row, i) => {
      const value = Number(row.value), next = angle + value / total * Math.PI * 2;
      const start = [110 + 82 * Math.cos(angle), 110 + 82 * Math.sin(angle)], end = [110 + 82 * Math.cos(next), 110 + 82 * Math.sin(next)];
      const large = next - angle > Math.PI ? 1 : 0;
      const path = svg("path", { d: `M110,110 L${start[0]},${start[1]} A82,82 0 ${large} 1 ${end[0]},${end[1]} Z`, fill: palette[i % palette.length], class: "donut-segment" }); title(path, `${row.label}: ${number(value)} (${Math.round(value / total * 100)}%)`); chart.appendChild(path); angle = next;
      const line = document.createElement("div"); line.className = "legend-row"; line.innerHTML = `<span class="legend-swatch" style="background:${palette[i % palette.length]}"></span><span>${String(row.label).replace(/[&<>"']/g, "")}</span><strong>${number(value)}</strong>`; legend.appendChild(line);
    });
    const hole = svg("circle", { cx: 110, cy: 110, r: 54, fill: "#fff" }); chart.appendChild(hole);
    const count = svg("text", { x: 110, y: 108, class: "donut-total" }); count.textContent = number(total); chart.appendChild(count);
    const caption = svg("text", { x: 110, y: 128, class: "donut-caption" }); caption.textContent = "CASES"; chart.appendChild(caption); host.appendChild(chart);
  }

  function bars(id, rows, institution = false) {
    const host = document.getElementById(id); const width = 520, rowHeight = 34, height = Math.max(75, rows.length * rowHeight + 8);
    const chart = svg("svg", { viewBox: `0 0 ${width} ${height}`, role: "img" });
    const max = Math.max(1, ...rows.map((r) => Number(r.value)));
    if (!rows.length) { const empty = svg("text", { x: width / 2, y: height / 2, "text-anchor": "middle", class: "chart-axis-label" }); empty.textContent = "No cases in this period"; chart.appendChild(empty); host.appendChild(chart); return; }
    rows.forEach((row, i) => {
      const y = 5 + i * rowHeight, label = svg("text", { x: 0, y: y + 13, class: "bar-label" });
      const text = String(row.label); label.textContent = text.length > (institution ? 28 : 18) ? `${text.slice(0, institution ? 27 : 17)}…` : text; title(label, text); chart.appendChild(label);
      const x0 = 120, trackW = 330, barY = y + 19; chart.appendChild(svg("rect", { x: x0, y: barY, width: trackW, height: 8, rx: 4, class: "bar-track" }));
      const fill = svg("rect", { x: x0, y: barY, width: trackW * Number(row.value) / max, height: 8, rx: 4, class: institution ? "bar-fill institution-bar" : "bar-fill" }); title(fill, `${text}: ${number(row.value)} cases`); chart.appendChild(fill);
      const value = svg("text", { x: 465, y: barY + 8, class: "bar-value" }); value.textContent = number(row.value); chart.appendChild(value);
    });
    host.appendChild(chart);
  }
  trendChart(); outcomeChart(); bars("type-chart", data.types); bars("institution-chart", data.institutions, true);
})();
