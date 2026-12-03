/* ADYPU Payroll – small UI helpers (needs jQuery + DataTables from ERP) */
$(function () {
  if ($.fn.DataTable) {
    $('table.pr-dt').each(function () {
      var t = $(this);
      t.DataTable({
        pageLength: 25, order: [], responsive: false, scrollX: true,
        dom: "<'row'<'col-sm-6'B><'col-sm-6'f>>rt<'row'<'col-sm-5'i><'col-sm-7'p>>",
        buttons: [{ extend: 'excelHtml5', text: '<i class="fas fa-file-excel"></i> Excel', className: 'btn-sm btn-success' },
                  { extend: 'print', text: '<i class="fas fa-print"></i> Print', className: 'btn-sm btn-secondary' }]
      });
    });
  }
  // drag & drop for file inputs
  $('.dropzone-lite').each(function () {
    var dz = $(this), inp = dz.find('input[type=file]'), lbl = dz.find('.dz-label');
    dz.on('click', function (e) { if (e.target !== inp[0]) inp.trigger('click'); });
    dz.on('dragover', function (e) { e.preventDefault(); dz.addClass('drag'); }).on('dragleave drop', function () { dz.removeClass('drag'); });
    dz.on('drop', function (e) { e.preventDefault(); inp[0].files = e.originalEvent.dataTransfer.files; inp.trigger('change'); });
    inp.on('change', function () { if (this.files.length) lbl.text(this.files[0].name); });
  });
  $('[data-confirm]').on('click submit', function (e) { if (!confirm($(this).data('confirm'))) { e.preventDefault(); return false; } });
});
