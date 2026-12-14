/* QuBox dashboard uses the application's existing shell, safe rendering, and CSV utilities. */
const qbState = { data: null, filters: { brand: "", version: "", status: "", storeStatus: "", query: "" }, page: 1, pageSize: 50, sort: "status", direction: "desc", auto: true, timer: null, controller: null, sequence: 0 };

function stopQuBoxRefresh() {
    clearInterval(qbState.timer);
    qbState.timer = null;
    qbState.controller?.abort();
    qbState.controller = null;
    qbState.sequence++;
}

function qbEastern(value) {
    if (!value) return "Unavailable";
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? "Unavailable" : new Intl.DateTimeFormat("en-US", { timeZone: "America/New_York", year: "numeric", month: "short", day: "numeric", hour: "numeric", minute: "2-digit", second: "2-digit", timeZoneName: "short" }).format(date);
}

function qbNumber(value) { return Number(value || 0).toLocaleString("en-US"); }
function qbPercent(value) { return value == null ? "—" : Number(value).toFixed(2) + "%"; }
function qbCount(brand, status, value, title) {
    return `<button type="button" class="qb-count" data-qb-summary-brand="${escapeHtml(brand)}" data-qb-summary-status="${escapeHtml(status)}" aria-label="${escapeHtml(title)}">${escapeHtml(value)}</button>`;
}

async function renderQuBoxDashboard() {
    if (!canAccess("qubox_dashboard")) return renderHome();
    stopQuBoxRefresh();
    state.currentPage = "quboxDashboard";
    app.innerHTML = shell(header() + `
        <section class="qb-page" id="qbPage" aria-label="QuBox Dashboard">
            <div class="qb-heading">
                <div><h2>QuBox Dashboard</h2><p class="subtle">Versions and operational visibility across brands.</p></div>
                <div class="row-actions">
                    <label class="qb-auto"><input type="checkbox" id="qbAuto" ${qbState.auto ? "checked" : ""}> Auto refresh · 60 sec</label>
                    <button class="btn" id="qbExport" type="button">Export to CSV</button>
                    <button class="btn primary" id="qbRefresh" type="button">Refresh data</button>
                </div>
            </div>
            <div id="qbMessage" class="qb-message" role="status" aria-live="polite"></div>
            <div class="qb-data-note" id="qbDataNote">Loading the latest imported data…</div>
            <section class="panel qb-panel" aria-labelledby="qbSummaryHeading">
                <div class="qb-section-heading"><h3 id="qbSummaryHeading">Brand Summary</h3><span class="subtle">Click a count to show matching QuBoxes below.</span></div>
                <div class="table-wrap"><table class="qb-summary"><thead><tr><th scope="col">Brand</th><th scope="col">Total QuBoxes</th><th scope="col">Live</th><th scope="col">Not Operational</th><th scope="col" title="Current availability: Live QuBoxes divided by total expected QuBoxes.">Uptime %</th></tr></thead><tbody id="qbSummaryBody"></tbody><tfoot id="qbSummaryTotal"></tfoot></table></div>
                <p class="subtle qb-method">Live = present in the latest snapshot and last seen within 48 hours. Uptime % represents current availability. Co-branded QuBoxes appear under each matching brand; the fleet total counts each device once.</p>
            </section>
            <section class="panel qb-panel" aria-labelledby="qbDetailsHeading">
                <div class="qb-section-heading"><h3 id="qbDetailsHeading">QuBox Details</h3><button class="qb-count" id="qbClear" type="button">Clear filters</button></div>
                <div class="qb-filters">
                    <label>Brand<select class="text-input" id="qbBrand" data-qb-filter="brand"><option value="">All brands</option></select></label>
                    <label>Version<select class="text-input" id="qbVersion" data-qb-filter="version"><option value="">All versions</option></select></label>
                    <label>QuBox Status<select class="text-input" id="qbStatus" data-qb-filter="status"><option value="">All statuses</option><option>Live</option><option>Not Operational</option></select></label>
                    <label>Store Status<select class="text-input" id="qbStoreStatus" data-qb-filter="storeStatus"><option value="">All store statuses</option></select></label>
                    <label class="qb-search">Search stores or devices<input class="text-input" type="search" id="qbSearch" placeholder="Store number, name, QU ID, device…" value="${escapeHtml(qbState.filters.query)}" autocomplete="off"></label>
                </div>
                <div id="qbVersionBreakdown" class="qb-versions"></div>
                <div class="qb-section-heading"><span id="qbResultCount" aria-live="polite"></span><span class="subtle">Last communication is shown in Eastern Time.</span></div>
                <div class="table-wrap"><table class="qb-details"><thead><tr>${[
                    ["brands", "Brand"], ["storeNumber", "Store Number"], ["storeName", "Store Name"], ["quStoreId", "QU Store ID"], ["deviceName", "QuBox"], ["version", "QuBox Version"], ["status", "Operational Status"], ["storeStatus", "Store Status"], ["lastCommunicationAt", "Last Communication"]
                ].map(([key, label]) => `<th scope="col" data-qb-sort-heading="${key}"><button class="qb-sort" data-qb-sort="${key}" type="button">${label}</button></th>`).join("")}<th scope="col">View Terminals</th></tr></thead><tbody id="qbDetailsBody"></tbody></table></div>
                <div class="qb-pagination"><span id="qbPageLabel"></span><div class="row-actions"><button class="btn" id="qbPrevious" type="button">Previous</button><button class="btn" id="qbNext" type="button">Next</button></div></div>
            </section>
        </section>`, "quboxDashboard");
    bindShell();
    const mount = document.getElementById("qbPage");
    mount.addEventListener("click", qbHandleClick);
    mount.addEventListener("change", event => {
        const key = event.target.dataset.qbFilter;
        if (key) { qbState.filters[key] = event.target.value; qbState.page = 1; qbRenderDetails(); }
        if (event.target.id === "qbAuto") { qbState.auto = event.target.checked; qbStartTimer(); }
    });
    document.getElementById("qbSearch").addEventListener("input", event => { qbState.filters.query = event.target.value; qbState.page = 1; qbRenderDetails(); });
    if (qbState.data) qbRenderData();
    await loadQuBoxDashboard();
    if (state.currentPage === "quboxDashboard") qbStartTimer();
}

function qbStartTimer() {
    clearInterval(qbState.timer);
    qbState.timer = null;
    if (qbState.auto && state.currentPage === "quboxDashboard") qbState.timer = setInterval(() => {
        if (state.currentPage !== "quboxDashboard" || !state.user) return stopQuBoxRefresh();
        if (!document.hidden) loadQuBoxDashboard();
    }, 60000);
}

async function loadQuBoxDashboard() {
    if (qbState.controller || state.currentPage !== "quboxDashboard") return;
    const sequence = ++qbState.sequence;
    qbState.controller = new AbortController();
    const controller = qbState.controller;
    const button = document.getElementById("qbRefresh");
    if (button) button.disabled = true;
    const message = document.getElementById("qbMessage");
    if (message) { message.textContent = "Refreshing saved data…"; message.classList.remove("qb-error"); }
    try {
        const response = await fetch("api/qubox.php", { cache: "no-store", signal: controller.signal });
        const payload = await parseJsonResponse(response);
        if (!response.ok || !payload.ok) throw new Error(payload.error || "Could not refresh QuBox data.");
        if (state.currentPage !== "quboxDashboard" || sequence !== qbState.sequence) return;
        qbState.data = payload.dashboard;
        qbRenderData();
        message.textContent = "Last checked: " + qbEastern(new Date().toISOString());
    } catch (error) {
        if (error.name !== "AbortError" && state.currentPage === "quboxDashboard" && sequence === qbState.sequence) {
            message.textContent = "Refresh failed: " + error.message + (qbState.data ? " Displaying the previous data." : "");
            message.classList.add("qb-error");
        }
    } finally {
        if (qbState.controller === controller) qbState.controller = null;
        if (state.currentPage === "quboxDashboard" && sequence === qbState.sequence && button) button.disabled = false;
    }
}

function qbRenderData() {
    const data = qbState.data;
    if (!data || !document.getElementById("qbPage")) return;
    const row = (brand, counts) => `<tr><th scope="row">${brand ? escapeHtml(brand) : "Total · unique QuBoxes"}</th>
        <td>${qbCount(brand, "", qbNumber(counts.total), brand + " total QuBoxes")}</td>
        <td>${qbCount(brand, "Live", qbNumber(counts.live), brand + " Live QuBoxes")}</td>
        <td>${qbCount(brand, "Not Operational", qbNumber(counts.notOperational), brand + " Not Operational QuBoxes")}</td>
        <td>${qbCount(brand, "Live", qbPercent(counts.uptimePercent), brand + " current availability")}</td></tr>`;
    document.getElementById("qbSummaryBody").innerHTML = data.brands.map(item => row(item.brand, item)).join("");
    document.getElementById("qbSummaryTotal").innerHTML = row("", data.summary);
    const note = document.getElementById("qbDataNote");
    note.classList.toggle("qb-stale", data.stale);
    note.textContent = `Last successful data refresh: ${qbEastern(data.importedAt)} · Store information: ${qbEastern(data.storeImportedAt)}. ${data.stale ? "Terminal data is older than 48 hours or unavailable. " : ""}Refresh reloads saved imports. ${data.inferredCount} expected missing QuBoxes included. ${data.unmappedCount} devices have no verified QU link.`;
    const fill = (id, key, label, values) => {
        const select = document.getElementById(id);
        if (qbState.filters[key] && !values.includes(qbState.filters[key])) qbState.filters[key] = "";
        select.innerHTML = `<option value="">${label}</option>` + values.map(value => `<option value="${escapeHtml(value)}">${escapeHtml(value)}</option>`).join("");
        select.value = qbState.filters[key];
    };
    fill("qbBrand", "brand", "All brands", data.brands.map(b => b.brand));
    fill("qbVersion", "version", "All versions", [...new Set(data.rows.map(r => r.version))].sort((a, b) => b.localeCompare(a, undefined, { numeric: true })));
    fill("qbStoreStatus", "storeStatus", "All store statuses", [...new Set(data.rows.map(r => r.storeStatus))].sort());
    document.getElementById("qbStatus").value = qbState.filters.status;
    qbRenderDetails();
}

function qbFilteredRows() {
    const f = qbState.filters;
    const query = f.query.toLocaleLowerCase().trim();
    return (qbState.data?.rows || []).filter(row =>
        (!f.brand || row.brands.includes(f.brand)) && (!f.version || row.version === f.version) &&
        (!f.status || row.status === f.status) && (!f.storeStatus || row.storeStatus === f.storeStatus) &&
        (!query || [row.brands.join(" "), row.storeNumber, row.storeName, row.quStoreId, row.deviceName, row.version].join(" ").toLocaleLowerCase().includes(query))
    ).sort((a, b) => {
        const left = qbState.sort === "brands" ? a.brands.join(" / ") : a[qbState.sort] || "";
        const right = qbState.sort === "brands" ? b.brands.join(" / ") : b[qbState.sort] || "";
        return String(left).localeCompare(String(right), undefined, { numeric: true }) * (qbState.direction === "asc" ? 1 : -1) || a.key.localeCompare(b.key);
    });
}

function qbRenderDetails() {
    if (!document.getElementById("qbDetailsBody")) return;
    const rows = qbFilteredRows();
    const pages = Math.max(1, Math.ceil(rows.length / qbState.pageSize));
    qbState.page = Math.max(1, Math.min(pages, qbState.page));
    const shown = rows.slice((qbState.page - 1) * qbState.pageSize, qbState.page * qbState.pageSize);
    document.getElementById("qbDetailsBody").innerHTML = shown.map(row => `<tr>
        <td>${escapeHtml(row.brands.join(" / "))}</td><td>${escapeHtml(row.storeNumber || "Unavailable")}</td>
        <td>${escapeHtml(row.storeName)}</td><td>${escapeHtml(row.quStoreId || "Unverified")}</td>
        <td>${escapeHtml(row.deviceName)}${row.inferred ? '<small class="subtle qb-block">Expected device missing</small>' : ""}</td>
        <td><span class="qb-version">${escapeHtml(row.version)}</span></td>
        <td><span class="qb-status ${row.status === "Live" ? "qb-live" : "qb-down"}" title="${escapeHtml(row.reason)}">${escapeHtml(row.status)}</span></td>
        <td>${escapeHtml(row.storeStatus)}</td><td>${escapeHtml(qbEastern(row.lastCommunicationAt))}</td>
        <td>${row.terminalsUrl && /^https:\/\/admin\.qubeyond\.com\/configuration\/stores\/[1-9][0-9]*\/terminals$/.test(row.terminalsUrl)
            ? `<a href="${escapeHtml(row.terminalsUrl)}" target="_blank" rel="noopener noreferrer">View Terminals ↗</a>`
            : '<span class="subtle">QU ID unverified</span>'}</td></tr>`).join("") || '<tr><td colspan="10" class="empty">No QuBoxes match these filters.</td></tr>';
    document.getElementById("qbResultCount").textContent = `${qbNumber(rows.length)} matching QuBoxes`;
    document.getElementById("qbPageLabel").textContent = `Page ${qbState.page} of ${pages} · ${shown.length} displayed`;
    document.getElementById("qbPrevious").disabled = qbState.page <= 1;
    document.getElementById("qbNext").disabled = qbState.page >= pages;
    document.getElementById("qbExport").disabled = rows.length === 0;
    document.querySelectorAll("[data-qb-sort-heading]").forEach(th => th.setAttribute("aria-sort", th.dataset.qbSortHeading === qbState.sort ? (qbState.direction === "asc" ? "ascending" : "descending") : "none"));
    const groups = new Map();
    rows.forEach(row => row.brands.filter(brand => !qbState.filters.brand || brand === qbState.filters.brand).forEach(brand => {
        if (!groups.has(brand)) groups.set(brand, { total: 0, versions: new Map() });
        const group = groups.get(brand); group.total++;
        group.versions.set(row.version, (group.versions.get(row.version) || 0) + 1);
    }));
    document.getElementById("qbVersionBreakdown").innerHTML = '<h4>Version breakdown by brand</h4>' + ([...groups.entries()].map(([brand, group]) => `<div class="qb-version-group"><strong>${escapeHtml(brand)}</strong><div>${[...group.versions.entries()].sort(([a], [b]) => b.localeCompare(a, undefined, { numeric: true })).map(([version, count]) => `<button type="button" class="qb-version-chip" data-qb-version="${escapeHtml(version)}" data-qb-version-brand="${escapeHtml(brand)}"><span>${escapeHtml(version)}</span><b>${qbNumber(count)}</b><span>${(count * 100 / group.total).toFixed(2)}%</span></button>`).join("")}</div></div>`).join("") || '<p class="subtle">No version data for the current filters.</p>') + '<p class="subtle qb-method">Percentages use all matching QuBoxes within each brand, including unknown versions.</p>';
}

function qbHandleClick(event) {
    const summary = event.target.closest("[data-qb-summary-brand]");
    if (summary) {
        qbState.filters = { brand: summary.dataset.qbSummaryBrand, status: summary.dataset.qbSummaryStatus, version: "", storeStatus: "", query: "" };
        qbState.page = 1; document.getElementById("qbSearch").value = ""; qbRenderData();
        document.getElementById("qbDetailsHeading").scrollIntoView({ behavior: "smooth", block: "start" }); return;
    }
    const version = event.target.closest("[data-qb-version]");
    if (version) { qbState.filters.brand = version.dataset.qbVersionBrand; qbState.filters.version = version.dataset.qbVersion; qbState.page = 1; qbRenderData(); return; }
    const sort = event.target.closest("[data-qb-sort]");
    if (sort) { qbState.direction = qbState.sort === sort.dataset.qbSort && qbState.direction === "asc" ? "desc" : "asc"; qbState.sort = sort.dataset.qbSort; qbRenderDetails(); return; }
    const id = event.target.closest("button")?.id;
    if (id === "qbRefresh") loadQuBoxDashboard();
    if (id === "qbPrevious") { qbState.page--; qbRenderDetails(); }
    if (id === "qbNext") { qbState.page++; qbRenderDetails(); }
    if (id === "qbClear") { qbState.filters = { brand: "", version: "", status: "", storeStatus: "", query: "" }; qbState.page = 1; document.getElementById("qbSearch").value = ""; qbRenderData(); }
    if (id === "qbExport") {
        const columns = ["Brand", "Store Number", "Store Name", "QU Store ID", "QuBox", "QuBox Version", "Operational Status", "Store Status", "Last Communication (Eastern)", "View Terminals"];
        const rows = qbFilteredRows().map(row => [row.brands.join(" / "), row.storeNumber, row.storeName, row.quStoreId, row.deviceName, row.version, row.status, row.storeStatus, qbEastern(row.lastCommunicationAt), row.terminalsUrl || ""]);
        const content = [columns, ...rows].map(row => row.map(csvCell).join(",")).join("\r\n");
        downloadFile("qubox-dashboard-" + new Date().toISOString().slice(0, 10) + ".csv", "\uFEFF" + content, "text/csv;charset=utf-8;");
    }
}
