import DataTable from 'datatables.net-bs5';
import 'datatables.net-bs5/css';

export function startServerTable(table, { fields, emptyTable, fallback, actions = false, fixedPageLength = null }) {
    const history = new DataTable(table, {
        ajax: table.dataset.source,
        serverSide: true,
        processing: true,
        pageLength: fixedPageLength ?? 25,
        lengthChange: fixedPageLength === null,
        lengthMenu: [10, 25, 50],
        order: actions ? [] : [[0, 'desc']],
        orderMulti: false,
        searchDelay: 400,
        columns: fields.map((field) => field === 'actions'
            ? { data: field, orderable: false, searchable: false }
            : { data: field, render: DataTable.render.text() }),
        language: {
            emptyTable,
            zeroRecords: 'Aramanıza uyan kayıt bulunamadı.',
            search: 'Ara:',
            lengthMenu: 'Sayfa başına _MENU_ kayıt',
            info: '_TOTAL_ kayıttan _START_–_END_ arası',
            infoEmpty: 'Kayıt yok',
            infoFiltered: '(_MAX_ kayıttan filtrelendi)',
            processing: 'Yükleniyor…',
            paginate: { first: 'İlk', last: 'Son', next: 'Sonraki', previous: 'Önceki' },
        },
    });
    history.on('draw', () => {
        document.querySelector(fallback).hidden = true;
    });
}
