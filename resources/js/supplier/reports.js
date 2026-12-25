import { fetchWithLoading, showLoading, hideLoading } from '../loading';
import { notify } from '../notifications';
import { escapeHtml } from './table-helpers';
import DataTable from 'datatables.net-bs5';
import { jsPDF } from 'jspdf';
import autoTable from 'jspdf-autotable';
import ExcelJS from 'exceljs';

// Format integer cents without dividing into an imprecise floating currency value.
function money(value) {
    if (!Number.isSafeInteger(value)) throw new Error('Financial total exceeds safe integer precision.');
    const absolute = Math.abs(value),
        whole = BigInt(Math.floor(absolute / 100));
    const signed = value < 0 ? (whole === 0n ? -0 : -whole) : whole;
    return new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' })
        .formatToParts(signed)
        .map((part) => (part.type === 'fraction' ? String(absolute % 100).padStart(2, '0') : part.value))
        .join('');
}
// Reject aggregate overflow rather than silently rounding totals or quantities.
function checkedAdd(total, value) {
    if (!Number.isSafeInteger(total) || !Number.isSafeInteger(value) || !Number.isSafeInteger(total + value))
        throw new Error('Report total exceeds safe integer precision.');
    return total + value;
}
function sum(rows, key) {
    let total = 0;
    for (const row of rows) {
        total = checkedAdd(total, row[key]);
    }
    return total;
}
const textColumn = (key, title) => ({ key, title });
const numericColumn = (key, title) => ({ key, title, number: true });
const moneyColumn = (key, title) => ({ key, title, money: true });

const definitions = {
    sales: {
        title: 'Sales Report',
        note: 'Completed-order sales less recorded refunds. Refunds are attributed to the original completion date.',
        columns: [
            textColumn('id', 'Sale ID'),
            textColumn('order', 'Order ID'),
            textColumn('client', 'Client'),
            textColumn('date', 'Completed'),
            moneyColumn('gross', 'Gross Sales'),
            moneyColumn('refund', 'Refunds'),
            moneyColumn('net', 'Net Sales'),
        ],
    },
    payments: {
        title: 'Payments Report',
        note: 'Original amounts are retained after refunds. Pending payments are excluded from confirmed collections; refunds-to-date and net collections are attributed to the original recorded receipt date. This is not a cash-period statement.',
        columns: [
            textColumn('id', 'Payment ID'),
            textColumn('order', 'Order ID'),
            textColumn('client', 'Client'),
            textColumn('date', 'Recorded'),
            textColumn('method', 'Method'),
            moneyColumn('amount', 'Amount'),
            textColumn('status', 'Status'),
            moneyColumn('refund', 'Refunds'),
            moneyColumn('net', 'Net Collection'),
        ],
    },
    inventory: {
        title: 'Inventory Report',
        note: 'Physical stock and reservations are distinct. Stem and Bouquet quantities must never be combined into one stock total.',
        columns: [
            textColumn('code', 'Item Code'),
            textColumn('item', 'Item'),
            textColumn('unit', 'Unit'),
            numericColumn('onHand', 'On-Hand'),
            numericColumn('reserved', 'Reserved'),
            numericColumn('available', 'Available'),
            numericColumn('minimum', 'Minimum'),
            textColumn('status', 'Status'),
        ],
    },
    orders: {
        title: 'Orders Report',
        note: 'Order status and payment status are independent. Cancelled order amounts are not completed sales.',
        columns: [
            textColumn('id', 'Order ID'),
            textColumn('client', 'Client'),
            textColumn('date', 'Order Date'),
            textColumn('method', 'Fulfillment'),
            textColumn('status', 'Status'),
            moneyColumn('total', 'Order Total'),
        ],
    },
    delivery: {
        title: 'Delivery Report',
        note: 'Delivery records only; Pickup orders are excluded. This summary counts current delivery statuses, not historical attempt performance.',
        columns: [
            textColumn('id', 'Delivery ID'),
            textColumn('order', 'Order ID'),
            textColumn('client', 'Client'),
            textColumn('date', 'Scheduled Date'),
            textColumn('person', 'Personnel'),
            textColumn('status', 'Status'),
        ],
    },
    clients: {
        title: 'Clients Report',
        note: 'Client activity uses registered client identities. Net completed purchases include recorded refunds.',
        columns: [
            textColumn('id', 'Client ID'),
            textColumn('name', 'Client'),
            textColumn('email', 'Email'),
            textColumn('registered', 'Registered'),
            textColumn('status', 'Status'),
            numericColumn('orders', 'Orders'),
            moneyColumn('purchases', 'Net Completed Purchases'),
        ],
    },
    spoilage: {
        title: 'Spoilage Report',
        note: 'Includes recorded Stock-Out movements marked Spoilage. Quantities remain separate by unit.',
        columns: [
            textColumn('id', 'Event ID'),
            textColumn('date', 'Recorded'),
            textColumn('item', 'Item'),
            textColumn('batch', 'Batch'),
            textColumn('unit', 'Unit'),
            numericColumn('quantity', 'Spoiled Quantity'),
            textColumn('reason', 'Remarks'),
        ],
    },
};

// Validate the entire response before replacing the previous canonical snapshot.
function validateSnapshot(snapshot) {
    if (
        !snapshot ||
        snapshot.timezone !== 'Asia/Manila' ||
        typeof snapshot.generatedAt !== 'string' ||
        !Number.isFinite(Date.parse(snapshot.generatedAt))
    )
        throw new Error('Invalid report snapshot timestamp.');
    for (const [key, definition] of Object.entries(definitions)) {
        const rows = snapshot.data?.[key];
        if (!Array.isArray(rows)) throw new Error(`Missing ${key} report records.`);
        for (const row of rows) {
            if (!row || typeof row !== 'object') throw new Error('Invalid report record.');
            for (const column of definition.columns) {
                const value = row[column.key];
                if (column.money || column.number) {
                    if (!Number.isSafeInteger(value) || (column.money && Math.abs(value) > 999999999999))
                        throw new Error(`Invalid ${key} ${column.title}.`);
                } else if (typeof value !== 'string') throw new Error(`Invalid ${key} ${column.title}.`);
            }
            if (key === 'sales' && checkedAdd(row.net, row.refund) !== row.gross)
                throw new Error('Sales totals do not reconcile.');
            if (key === 'payments') {
                if (
                    !['Pending', 'Confirmed', 'Refunded'].includes(row.status) ||
                    !Number.isSafeInteger(row.verified) ||
                    row.amount < 0 ||
                    row.refund < 0 ||
                    row.refund > row.amount ||
                    row.verified !== (row.status === 'Pending' ? 0 : row.amount) ||
                    row.net !== row.verified - row.refund
                )
                    throw new Error('Payment totals do not reconcile.');
            }
            if (['inventory', 'spoilage'].includes(key) && !['Stem', 'Bouquet'].includes(row.unit))
                throw new Error('Invalid stock unit.');
            if (key === 'spoilage' && row.quantity <= 0) throw new Error('Invalid spoilage quantity.');
        }
        // Validate every numeric aggregate, including chart groups, before rendering.
        for (const column of definition.columns.filter((column) => column.money || column.number)) {
            sum(rows, column.key);
            // Any filtered subset or chart group must also remain exactly representable.
            sum(
                rows.filter((row) => row[column.key] > 0),
                column.key,
            );
            sum(
                rows.filter((row) => row[column.key] < 0),
                column.key,
            );
        }
        metricsFor(key, rows);
    }
    return structuredClone(snapshot);
}

function metricsFor(key, rows) {
    const count = (status) => rows.filter((row) => row.status === status).length;
    const byUnit = (unit, field) =>
        sum(
            rows.filter((row) => row.unit === unit),
            field,
        );
    if (key === 'sales')
        return [
            ['Sales', rows.length],
            ['Gross Sales', money(sum(rows, 'gross'))],
            ['Refunds', money(sum(rows, 'refund'))],
            ['Net Sales', money(sum(rows, 'net'))],
        ];
    if (key === 'payments')
        return [
            ['Confirmed Collections', money(sum(rows, 'verified'))],
            [
                'Pending Verification',
                money(
                    sum(
                        rows.filter((row) => row.status === 'Pending'),
                        'amount',
                    ),
                ),
            ],
            ['Refunds', money(sum(rows, 'refund'))],
            ['Net Collections', money(sum(rows, 'net'))],
        ];
    if (key === 'inventory')
        return [
            ['Stem On-Hand', byUnit('Stem', 'onHand')],
            ['Bouquet On-Hand', byUnit('Bouquet', 'onHand')],
            ['Stem Reserved', byUnit('Stem', 'reserved')],
            ['Bouquet Reserved', byUnit('Bouquet', 'reserved')],
        ];
    if (key === 'orders')
        return [
            ['Orders', rows.length],
            ['Completed', count('Completed')],
            ['Cancelled', count('Cancelled')],
            ['Ongoing', rows.length - count('Completed') - count('Cancelled')],
        ];
    if (key === 'delivery')
        return [
            ['Deliveries', rows.length],
            ['Delivered', count('Delivered')],
            ['Failed', count('Failed')],
            ['Awaiting Completion', rows.length - count('Delivered') - count('Cancelled')],
        ];
    if (key === 'clients')
        return [
            ['Clients', rows.length],
            ['Active', count('Active')],
            ['Inactive', count('Inactive')],
            ['Net Completed Purchases', money(sum(rows, 'purchases'))],
        ];
    return [
        ['Recorded Events', rows.length],
        ['Spoiled Stems', byUnit('Stem', 'quantity')],
        ['Spoiled Bouquets', byUnit('Bouquet', 'quantity')],
        ['Affected Batches', new Set(rows.map((row) => row.batch)).size],
    ];
}

class ReportsUI {
    constructor() {
        this.key = 'sales';
        this.table = null;
        this.busy = false;
        this.loaded = false;
        this.snapshot = { data: Object.fromEntries(Object.keys(definitions).map((key) => [key, []])) };
        this.base = document.getElementById('reportPage').dataset.url.replace(/\/$/, '');
        this.render();
        document.getElementById('reportRefresh').addEventListener('click', () => this.load());
        this.load();
        document.getElementById('reportType').addEventListener('change', (event) => {
            this.key = event.target.value;
            this.render();
        });
        document
            .getElementById('reportSearch')
            .addEventListener('input', (event) => this.table.search(event.target.value).draw());
        document
            .getElementById('reportLength')
            .addEventListener('change', (event) => this.table.page.len(Number(event.target.value)).draw());
        document
            .querySelectorAll('[data-export]')
            .forEach((button) => button.addEventListener('click', () => this.export(button.dataset.export)));
    }

    // Refresh is explicit; exports never fetch or mix snapshots.
    async load() {
        if (this.busy) return;
        this.busy = true;
        this.setControls();
        document.getElementById('reportStatus').textContent = '';
        try {
            const response = await fetchWithLoading(`${this.base}/data`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            const payload = await response.json();
            if (!response.ok)
                throw new Error(payload.message || `Unable to load reports (${response.status}).`);
            this.snapshot = validateSnapshot(payload);
            this.loaded = true;
            this.render();
            document.getElementById('reportSnapshot').textContent =
                `Snapshot: ${this.snapshot.generatedAt} · Asia/Manila`;
            document.getElementById('reportStatus').textContent = 'Report snapshot refreshed.';
        } catch (error) {
            document.getElementById('reportStatus').textContent =
                `Refresh failed: ${error.message}${this.loaded ? ' Previous snapshot retained.' : ''}`;
        } finally {
            this.busy = false;
            this.setControls();
        }
    }

    // Disable conflicting operations while a snapshot or export is being prepared.
    setControls() {
        document.getElementById('reportRefresh').disabled = this.busy;
        document
            .querySelectorAll('[data-export]')
            .forEach((button) => (button.disabled = this.busy || !this.loaded));
    }

    // Rebuild the native sortable table for the chosen report type.
    render() {
        if (this.table) this.table.destroy();
        const definition = definitions[this.key];
        document.getElementById('reportDefinition').textContent = definition.note;
        document.getElementById('reportSearch').value = '';
        document.getElementById('reportStatus').textContent = '';
        const host = document.getElementById('reportTableHost');
        host.innerHTML =
            '<table id="reportTable"><thead><tr>' +
            definition.columns.map((column) => `<th scope="col">${escapeHtml(column.title)}</th>`).join('') +
            '</tr></thead><tbody></tbody></table>';
        this.table = new DataTable('#reportTable', {
            data: this.snapshot.data[this.key],
            autoWidth: false,
            pageLength: Number(document.getElementById('reportLength').value),
            order: [[0, 'asc']],
            layout: { topStart: null, topEnd: null, bottomStart: 'info', bottomEnd: 'paging' },
            language: {
                emptyTable: 'No report records available.',
                zeroRecords: 'No matching records found.',
                info: 'Showing _START_ to _END_ of _TOTAL_ entries',
                infoEmpty: 'Showing 0 to 0 of 0 entries',
                infoFiltered: '(filtered from _MAX_ total entries)',
                paginate: { first: '«', previous: '‹', next: '›', last: '»' },
            },
            columns: definition.columns.map((column) => ({
                data: column.key,
                className: column.number || column.money ? 'report-number' : '',
                render: (value, type) =>
                    type === 'display' ? escapeHtml(column.money ? money(value) : value) : value,
            })),
        });
        const table = document.getElementById('reportTable');
        const wrapper = document.createElement('div');
        wrapper.className = 'report-table-scroll';
        wrapper.tabIndex = 0;
        wrapper.setAttribute('role', 'region');
        wrapper.setAttribute('aria-label', `${definition.title}. Scroll horizontally for all columns.`);
        table.before(wrapper);
        wrapper.append(table);
        this.table.on('draw', () => this.updateSummary());
        this.updateSummary();
    }

    // Export and summaries use every matching row, regardless of the visible page.
    selectedRows() {
        return this.table.rows({ search: 'applied', order: 'applied' }).data().toArray();
    }

    // Keep summaries and chart synchronized with the current table search.
    updateSummary() {
        const rows = this.selectedRows();
        document.getElementById('reportSummary').innerHTML = metricsFor(this.key, rows)
            .map(
                ([label, value]) =>
                    `<div><span>${escapeHtml(label)}</span><strong>${escapeHtml(value)}</strong></div>`,
            )
            .join('');
        const definition = definitions[this.key];
        const groups = new Map();
        rows.forEach((row) => {
            let label;
            let value;
            if (this.key === 'sales') {
                label = row.date;
                value = row.net;
            } else if (this.key === 'inventory') {
                label = row.status;
                value = 1;
            } else if (this.key === 'spoilage') {
                label = `${row.unit} events`;
                value = 1;
            } else {
                label = row.status;
                value = 1;
            }
            groups.set(label, checkedAdd(groups.get(label) || 0, value));
        });
        const values = [...groups].sort((a, b) => a[0].localeCompare(b[0]));
        const maximum = Math.max(1, ...values.map(([, value]) => value));
        document.getElementById('reportChart').innerHTML =
            `<h2>${this.key === 'sales' ? 'Net Sales by Completion Date' : 'Record Count by Status / Type'}</h2>` +
            (values.length
                ? values
                      .map(
                          ([label, value]) =>
                              `<div class="report-bar"><div class="report-bar-label"><span>${escapeHtml(label)}</span><strong>${escapeHtml(this.key === 'sales' ? money(value) : value)}</strong></div><div class="report-track" aria-hidden="true"><div class="report-fill" style="width:${Math.max(0, (value / maximum) * 100)}%"></div></div></div>`,
                      )
                      .join('')
                : '<p class="report-definition">No matching records.</p>');
    }

    // Capture the loaded snapshot timestamp and all matching rows before async export.
    async export(kind) {
        if (this.busy || !this.loaded) return;
        this.busy = true;
        document.querySelectorAll('[data-export]').forEach((button) => (button.disabled = true));
        const definition = definitions[this.key];
        const rows = this.selectedRows();
        const timestamp = this.snapshot.generatedAt;
        const filename = `flowertrack-${this.key}-${timestamp.slice(0, 10)}`;
        const columns = definition.columns;
        const headings = columns.map((column) => column.title);
        const cells = rows.map((row) =>
            columns.map((column) => (column.money ? money(row[column.key]) : String(row[column.key]))),
        );
        const job = showLoading('Exporting...');
        try {
            if (kind === 'pdf') {
                const pdf = new jsPDF({ orientation: 'landscape' });
                pdf.setFontSize(16);
                pdf.text(`FlowerTrack IMS - ${definition.title}`, 14, 16);
                pdf.setFontSize(9);
                pdf.text('Search results across all pages · Asia/Manila', 14, 23);
                pdf.text(`Generated: ${timestamp}`, 14, 29);
                // Built-in PDF font lacks the peso symbol; label amounts as PHP.
                autoTable(pdf, {
                    startY: 35,
                    head: [headings],
                    body: cells.map((row) => row.map((value) => value.replaceAll('₱', 'PHP '))),
                    styles: { fontSize: 8, overflow: 'linebreak' },
                    headStyles: { fillColor: [23, 107, 58] },
                    margin: { left: 14, right: 14 },
                });
                pdf.save(`${filename}.pdf`);
            } else if (kind === 'excel') {
                const workbook = new ExcelJS.Workbook();
                workbook.creator = 'FlowerTrack IMS';
                const sheet = workbook.addWorksheet('Report');
                sheet.addRow([`FlowerTrack IMS - ${definition.title}`]);
                sheet.addRow(['Search results across all pages · Asia/Manila']);
                sheet.addRow([`Generated: ${timestamp}`]);
                sheet.addRow([definition.note]);
                sheet.addRow([]);
                sheet.addRow(headings);
                rows.forEach((row) =>
                    sheet.addRow(
                        columns.map((column) => {
                            const cents = row[column.key];
                            const value = column.money
                                ? Math.abs(cents) <= 999999999999
                                    ? cents / 100
                                    : money(cents).replaceAll('₱', 'PHP ')
                                : cents;
                            // Text is written as a string, never as an Excel formula object.
                            return typeof value === 'number' ? value : String(value);
                        }),
                    ),
                );
                columns.forEach((column, index) => {
                    sheet.getColumn(index + 1).width = column.money ? 18 : 25;
                    if (column.money) sheet.getColumn(index + 1).numFmt = '"PHP "#,##0.00';
                });
                sheet.getRow(6).font = { bold: true, color: { argb: 'FFFFFFFF' } };
                sheet.getRow(6).fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF176B3A' } };
                sheet.views = [{ state: 'frozen', ySplit: 6 }];
                sheet.autoFilter = { from: { row: 6, column: 1 }, to: { row: 6, column: columns.length } };
                const bytes = await workbook.xlsx.writeBuffer();
                this.download(
                    new Blob([bytes], {
                        type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    }),
                    `${filename}.xlsx`,
                );
            } else if (kind === 'print') {
                const frame = document.createElement('iframe');
                frame.style.position = 'fixed';
                frame.style.width = '0';
                frame.style.height = '0';
                frame.style.border = '0';
                const html = `<!doctype html><html><head><title>${escapeHtml(definition.title)}</title><style>@page{size:A4 landscape;margin:12mm}body{font-family:Arial,sans-serif;color:#344054}h1{font-size:20px}p{font-size:11px}table{width:100%;border-collapse:collapse;font-size:10px}th,td{padding:8px;border:1px solid #ddd;text-align:left}th{background:#eee7f3}thead{display:table-header-group}tr{break-inside:avoid}</style></head><body><h1>FlowerTrack IMS — ${escapeHtml(definition.title)}</h1><p>All matching rows · Asia/Manila · ${escapeHtml(timestamp)}</p><p>${escapeHtml(definition.note)}</p><table><thead><tr>${headings.map((value) => `<th>${escapeHtml(value)}</th>`).join('')}</tr></thead><tbody>${cells.map((row) => `<tr>${row.map((value) => `<td>${escapeHtml(value)}</td>`).join('')}</tr>`).join('')}</tbody></table></body></html>`;
                frame.onload = () => {
                    frame.contentWindow.addEventListener('afterprint', () => frame.remove(), { once: true });
                    frame.contentWindow.focus();
                    frame.contentWindow.print();
                };
                frame.srcdoc = html;
                document.body.append(frame);
            }
            notify(`${definition.title}: ${rows.length} matching records prepared for ${kind}.`);
        } catch (error) {
            notify(`Export failed: ${error.message}`, 'error');
        } finally {
            hideLoading(job);
            this.busy = false;
            document.querySelectorAll('[data-export]').forEach((button) => (button.disabled = false));
        }
    }

    // Release the download URL after the browser has consumed it.
    download(blob, name) {
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = name;
        document.body.append(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(url), 60000);
    }
}

// Initialize once after the page shell exists.
function initializeReports() {
    if (document.getElementById('reportPage') && !DataTable.isDataTable('#reportTable')) new ReportsUI();
}
if (document.readyState === 'loading')
    document.addEventListener('DOMContentLoaded', initializeReports, { once: true });
else initializeReports();
