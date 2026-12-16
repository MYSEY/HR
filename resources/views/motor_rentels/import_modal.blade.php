{{-- resources/views/motor_rentels/_import_modal.blade.php
     Controller ផ្ញើ $formRentals (id, title) ទៅទំព័របញ្ជី
     ប៊ូតុងបើក: <button class="btn btn-secondary" data-bs-toggle="modal" data-bs-target="#import_motor">Import</button> --}}
<div class="modal custom-modal fade" id="import_motor" role="dialog">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-body">
                <div class="form-header">
                    <h3>@lang('lang.import')</h3>
                </div>

                <div class="form-group mb-3">
                    <label>@lang('lang.form_rental') ({{ __('lang.download_template') }})</label>
                    <div style="max-height:150px;overflow:auto;border:1px solid #e6e0e0;border-radius:8px;padding:8px 12px">
                        <label class="d-block mb-1" style="font-weight:600">
                            <input type="checkbox" id="import_all" checked> @lang('lang.all')
                        </label>
                        @foreach ($formRentals as $f)
                            <label class="d-block mb-1">
                                <input type="checkbox" class="import_form" value="{{ $f->id }}" checked> {{ $f->title }}
                            </label>
                        @endforeach
                    </div>
                    <button type="button" class="btn btn-secondary mt-2" id="btnTemplate">@lang('lang.download_template')</button>
                    <small class="d-block text-muted mt-1">១ Sheet = ១ Form (ឈ្មោះ Sheet ត្រូវដូចឈ្មោះ Form) ហើយ Row 1 ជាឈ្មោះ column។</small>
                </div>

                <div class="form-group mb-3">
                    <label>Excel (.xlsx)</label>
                    <input type="file" id="import_file" class="form-control" accept=".xlsx,.xls">
                </div>

                <div class="submit-section" style="text-align:center">
                    <button type="button" class="btn btn-primary me-2" id="btnImport">
                        <span class="btn-text">@lang('lang.import')</span>
                        <span class="btn-loading" style="display:none"><i class="fa fa-spinner fa-spin"></i> @lang('lang.loading')</span>
                    </button>
                    <a href="javascript:void(0);" data-bs-dismiss="modal" data-dismiss="modal" class="btn btn-secondary">@lang('lang.cancel')</a>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    const importUrl   = "{{ url('motor-rentel/import') }}";
    const templateUrl = "{{ url('motor-rentel/import-template') }}";

    $(function () {
        const esc = s => $('<div>').text(s).html();

        // ជ្រើសទាំងអស់
        $('#import_all').on('change', function () { $('.import_form').prop('checked', this.checked); });
        $('.import_form').on('change', function () {
            $('#import_all').prop('checked', $('.import_form:checked').length === $('.import_form').length);
        });

        // ទាញ Template: ១ Sheet ក្នុង ១ Form ដែលបានជ្រើស
        $('#btnTemplate').on('click', function () {
            const ids = $('.import_form:checked').map(function () { return this.value; }).get();
            if (!ids.length) { new Noty({ text: 'Please select at least one form.', type: 'error', timeout: 2500 }).show(); return; }
            window.location.href = templateUrl + '?' + $.param({ forms: ids });
        });

        $('#btnImport').on('click', function () {
            const file = $('#import_file')[0].files[0];
            if (!file) { new Noty({ text: 'Please choose an Excel file.', type: 'error', timeout: 2500 }).show(); return; }

            const fd = new FormData();
            fd.append('file', file);
            fd.append('_token', '{{ csrf_token() }}');

            const $btn = $(this).prop('disabled', true);
            $btn.find('.btn-text').hide(); $btn.find('.btn-loading').show();

            $.ajax({
                url: importUrl, type: 'POST', data: fd, processData: false, contentType: false, dataType: 'JSON',
                success: function (res) {
                    new Noty({ text: res.message, type: 'success', timeout: 2000 }).show();
                    setTimeout(function () { window.location.reload(); }, 1200);
                },
                error: function (xhr) {
                    const res = xhr.responseJSON || {};
                    let list = [];
                    if (res.errors) list = Array.isArray(res.errors) ? res.errors : Object.values(res.errors).flat();

                    Swal.fire({
                        icon: 'error',
                        title: 'Import failed',
                        html: list.length
                            ? '<div style="text-align:left;max-height:300px;overflow:auto"><ul style="padding-left:18px;margin:0">'
                              + list.map(e => '<li>' + esc(e) + '</li>').join('') + '</ul></div>'
                            : esc(res.message || 'Error'),
                        confirmButtonText: 'OK',
                        customClass: { confirmButton: 'btn btn-primary' }
                    });
                },
                complete: function () {
                    $btn.prop('disabled', false); $btn.find('.btn-loading').hide(); $btn.find('.btn-text').show();
                }
            });
        });
    });
</script>