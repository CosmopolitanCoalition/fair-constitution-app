/* v-stack-table: the narrow form of a plain table (lane F29-W3).
 *
 * Below 40rem a table with the class .table--stack reads as a list of cards: one card for a row, one
 * line for a cell, the column name before each value (cga/civic-devices.css, section 3). The column
 * name comes from the cell's data-label. Ui/DataTable writes it for its own tables. For a table a page
 * writes by hand, this directive does the same work: it adds .table--stack and copies the text of each
 * head cell to data-label on the cells of its column, after each draw.
 *
 *   <script setup> import { vStackTable } from '@/lib/stackTable.js'; </script>
 *   <table v-stack-table class="me-table"> ... </table>
 *
 * A cell that spans columns takes the name of its first column. A table with no head row gets the
 * class only. Nothing else in the table changes.
 */

/** The names of the columns, from the last row of the head. Exported for tests. */
export function columnNames(table) {
    const rows = table?.tHead?.rows;
    if (!rows || !rows.length) return [];
    const names = [];
    for (const cell of rows[rows.length - 1].cells) {
        // A head that sorts (Ui/SortTh) holds a button. Its first part is the name; the rest is the state of the sort.
        const name = cell.querySelector?.('.table-sort > span') ?? cell;
        const text = String(name.textContent || '').replace(/\s+/g, ' ').trim();
        for (let i = 0; i < (Number(cell.colSpan) || 1); i++) names.push(text);
    }
    return names;
}

/** Add the class and the labels. Exported for tests. */
export function stackTable(table) {
    if (!table) return;
    table.classList?.add('table--stack');
    const names = columnNames(table);
    if (!names.length) return;
    for (const body of table.tBodies || []) {
        for (const row of body.rows) {
            let col = 0;
            for (const cell of row.cells) {
                const name = names[col] ?? '';
                if (cell.getAttribute('data-label') !== name) cell.setAttribute('data-label', name);
                col += Number(cell.colSpan) || 1;
            }
        }
    }
}

export const vStackTable = {
    mounted: (el) => stackTable(el),
    updated: (el) => stackTable(el),
};
