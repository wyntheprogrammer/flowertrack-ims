@extends('layouts.supplier')

@section('title', 'Audit Trail')

@section('content')
    <div class="report-page"
         id="auditPage"
         data-url="{{ route('supplier.audit-trail.data') }}">

        <div class="report-card">
            <div class="report-header">
                <div>
                    <h1>Audit Trail</h1>
                    <p>Review system activity and changes to operational records.</p>
                </div>

                <div class="report-export-actions">
                    <button type="button" id="auditRefresh">
                        <i class="bi bi-arrow-clockwise" aria-hidden="true"></i>
                        Refresh
                    </button>

                    <button type="button" data-export="pdf">
                        <i class="bi bi-file-earmark-pdf" aria-hidden="true"></i>
                        PDF
                    </button>

                    <button type="button" data-export="excel">
                        <i class="bi bi-file-earmark-excel" aria-hidden="true"></i>
                        Excel
                    </button>

                    <button type="button" data-export="print">
                        <i class="bi bi-printer" aria-hidden="true"></i>
                        Print
                    </button>
                </div>
            </div>

            <p class="report-notice">
                Administrator access only. Activity records are read-only.
                Dates and times are displayed in Philippine time.
            </p>

            <div class="report-toolbar">
                <div class="report-length">
                    <label for="auditLength">Show</label>

                    <select id="auditLength">
                        <option value="5">5</option>
                        <option value="10">10</option>
                        <option value="25">25</option>
                        <option value="50">50</option>
                    </select>

                    <span>entries</span>
                </div>

                <div class="report-search">
                    <label class="visually-hidden" for="auditSearch">
                        Search audit activity
                    </label>

                    <i class="bi bi-search" aria-hidden="true"></i>

                    <input id="auditSearch"
                           type="search"
                           placeholder="Search user, action, module or record..."
                           autocomplete="off">
                </div>
            </div>

            <div class="report-table-container" id="auditTableHost"></div>

            <p class="report-status"
               id="auditStatus"
               role="status"
               aria-live="polite"></p>
        </div>
    </div>

    {{-- Activity details --}}
    <div class="modal fade"
         id="auditViewModal"
         tabindex="-1"
         aria-labelledby="auditViewTitle"
         aria-hidden="true">

        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
            <div class="modal-content audit-modal">
                <div class="modal-header">
                    <h5 class="modal-title" id="auditViewTitle">
                        <i class="bi bi-clock-history me-2" aria-hidden="true"></i>Activity details
                    </h5>

                    <button type="button"
                            class="btn-close"
                            data-bs-dismiss="modal"
                            aria-label="Close"></button>
                </div>

                <div class="modal-body" id="auditViewContent"></div>

                <div class="modal-footer">
                    <button type="button"
                            class="audit-close"
                            data-bs-dismiss="modal">
                        Close
                    </button>
                </div>
            </div>
        </div>
    </div>
@endsection