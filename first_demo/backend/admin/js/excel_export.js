/**
 * Reusable Excel (.xlsx) Workbook Exporter for Hungrily Admin Panel
 * Uses SheetJS (XLSX) when available, with UTF-8 CSV fallback if CDN is blocked.
 */
const ExcelExporter = (() => {
    const TODAY = () => new Date().toISOString().slice(0, 10);

    function sanitizeSheetName(name) {
        const cleaned = String(name || 'Sheet1').replace(/[\\/?*[\]:]/g, ' ').trim();
        return (cleaned || 'Sheet1').slice(0, 31);
    }

    function slugifyFilter(filters = {}) {
        const parts = [];
        ['state', 'district', 'taluka', 'area', 'status', 'date', 'search'].forEach((k) => {
            const val = String(filters[k] || '').trim();
            if (val && val.toLowerCase() !== 'all') {
                parts.push(val.replace(/[^a-z0-9]+/gi, '_').replace(/^_+|_+$/g, ''));
            }
        });
        const slug = parts.filter(Boolean).slice(0, 3).join('_');
        return slug ? `_${slug}` : '';
    }

    function buildFilterSummaryRows(appliedFilters = {}, totalRecords = 0) {
        const rows = [
            { Field: 'Exported At', Value: new Date().toLocaleString('en-IN') },
            { Field: 'Total Records', Value: totalRecords },
        ];
        Object.entries(appliedFilters).forEach(([key, value]) => {
            const valStr = String(value ?? '').trim();
            if (valStr && valStr.toLowerCase() !== 'all') {
                rows.push({
                    Field: `Filter: ${key.charAt(0).toUpperCase() + key.slice(1)}`,
                    Value: valStr,
                });
            }
        });
        return rows;
    }

    function computeColumnWidths(rows, headers) {
        return headers.map((header) => {
            let maxLen = String(header).length;
            for (let i = 0; i < Math.min(rows.length, 500); i++) {
                const cell = rows[i][header];
                const len = cell === null || cell === undefined ? 0 : String(cell).length;
                if (len > maxLen) maxLen = len;
            }
            return { wch: Math.min(48, Math.max(12, maxLen + 3)) };
        });
    }

    function downloadCsvFallback(filename, sheet) {
        const rows = sheet.rows || [];
        const headers = rows.length > 0 ? Object.keys(rows[0]) : (sheet.emptyHeaders || []);
        const esc = (v) => {
            const s = v === null || v === undefined ? '' : String(v);
            return /[",\r\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
        };
        const lines = [
            headers.map(esc).join(','),
            ...rows.map((r) => headers.map((h) => esc(r[h])).join(',')),
        ];
        const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = filename.replace(/\.xlsx$/i, '.csv');
        document.body.appendChild(a);
        a.click();
        a.remove();
        URL.revokeObjectURL(url);
    }

    function downloadWorkbook({ filename, sheets }) {
        if (!Array.isArray(sheets) || sheets.length === 0) {
            throw new Error('No worksheets provided for export.');
        }

        if (typeof window.XLSX === 'undefined') {
            downloadCsvFallback(filename, sheets[0]);
            return { format: 'csv', filename: filename.replace(/\.xlsx$/i, '.csv') };
        }

        const wb = window.XLSX.utils.book_new();
        const usedNames = new Set();

        sheets.forEach((sheet, idx) => {
            let sheetName = sanitizeSheetName(sheet.name || `Sheet${idx + 1}`);
            while (usedNames.has(sheetName)) {
                sheetName = sanitizeSheetName(`${sheetName.slice(0, 27)}_${idx + 1}`);
            }
            usedNames.add(sheetName);

            const rows = Array.isArray(sheet.rows) ? sheet.rows : [];
            let ws;
            let headers = [];

            if (rows.length > 0) {
                headers = Object.keys(rows[0]);
                ws = window.XLSX.utils.json_to_sheet(rows, { header: headers });
            } else {
                headers = Array.isArray(sheet.emptyHeaders) && sheet.emptyHeaders.length > 0
                    ? sheet.emptyHeaders
                    : ['Info'];
                const aoa = [headers];
                if (sheet.emptyMessage) {
                    aoa.push([sheet.emptyMessage]);
                }
                ws = window.XLSX.utils.aoa_to_sheet(aoa);
            }

            ws['!cols'] = computeColumnWidths(rows, headers);
            window.XLSX.utils.book_append_sheet(wb, ws, sheetName);
        });

        window.XLSX.writeFile(wb, filename);
        return { format: 'xlsx', filename };
    }

    return {
        today: TODAY,
        slugifyFilter,
        buildFilterSummaryRows,
        downloadWorkbook,
    };
})();
