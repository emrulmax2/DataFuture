import xlsx from "xlsx";
import { createIcons, icons } from "lucide";
import Tabulator from "tabulator-tables";
import TomSelect from "tom-select";

("use strict");

// Stable colour per category name, so a category keeps the same dot between
// rows and reloads.
const accCategoryDot = (function () {
    const palette = ['#0e766c', '#7d6bd6', '#e0972a', '#c86bb0', '#2f8fd1', '#5aa457', '#d1652f', '#b1000e', '#8a9693', '#5b2c6f'];
    return function (name) {
        const key = String(name || '');
        if (key === '') { return '#8a9693'; }
        let hash = 0;
        for (let i = 0; i < key.length; i++) {
            hash = (hash * 31 + key.charCodeAt(i)) >>> 0;
        }
        return palette[hash % palette.length];
    };
})();

var storageTransList = (function () {
    var _tableGen = function () {
        let storage = $('#storageTransList').attr('data-storage');
        let is_auditor = $('#storageTransList').attr('data-auditor');
        let queryStr = $('#searchTransaction').val();

        let tableContent = new Tabulator("#storageTransList", {
            ajaxURL: route("accounts.storage.trans.list"),
            ajaxParams: { storage: storage, queryStr : queryStr },
            ajaxFiltering: true,
            ajaxSorting: true,
            printAsHtml: true,
            printStyled: true,
            pagination: "remote",
            paginationSize: 20,
            paginationSizeSelector: [true, 20, 50, 100],
            layout: "fitColumns",
            responsiveLayout: "collapse",
            placeholder: "No matching records found",
            // Chevron pager. Tabulator assigns these with innerHTML, so the
            // lucide placeholders are swapped for SVG by the createIcons() call
            // in renderComplete(). The *_title entries carry the dropped text
            // through to title/aria-label.
            langs: {
                "default": {
                    "pagination": {
                        "first": '<i data-lucide="chevrons-left"></i>',
                        "first_title": "First Page",
                        "prev": '<i data-lucide="chevron-left"></i>',
                        "prev_title": "Prev Page",
                        "next": '<i data-lucide="chevron-right"></i>',
                        "next_title": "Next Page",
                        "last": '<i data-lucide="chevrons-right"></i>',
                        "last_title": "Last Page",
                    },
                },
            },
            columns: [
                {
                    title: "Date",
                    field: "transaction_date_2",
                    /* Wide enough for the longest date this formats to —
                       "28th September, 2026" in Public Sans 700 at 13.5px —
                       plus the 24px first-column indent and 10px right padding.
                       At 160 the content box was 126px against ~144px of text,
                       so every September and December date lost its year. */
                    width: 190,
                    formatter(cell, formatterParams) { 
                        var html = '<div class="block relative">';
                                html += '<div class="font-medium whitespace-nowrap '+(cell.getData().audit_status != 1 ? 'text-danger' : 'text-success')+'">';
                                    if(cell.getData().can_eidt == 1){
                                        html += '<a data-id="'+cell.getData().id+'" href="javascript:void(0);" class="editTransaction underline">';
                                    }
                                        html += cell.getData().transaction_date_2;
                                    if(cell.getData().can_eidt == 1){
                                        html += '</a>';
                                    }
                                html += '</div>';
                                html += '<div class="acc-st__tc text-slate-500 text-xs whitespace-nowrap mt-0.5 flex justify-start items-center">';
                                    if(cell.getData().doc_url != ''){
                                        html += '<a data-id="'+cell.getData().id+'" href="javascript:void(0);" target="_blank" class="downloadTransDoc text-success mr-2" style="position: relative; top: -1px;"><i data-lucide="hard-drive-download" class="w-4 h-4"></i></a>';
                                    }
                                    if(cell.getData().has_requisition > 0){
                                        html += '<a target="_blank" href="'+route('budget.management.show.req', cell.getData().has_requisition)+'" class="text-success mr-2" style="position: relative; top: -1px;"><i data-lucide="briefcase" class="w-4 h-4"></i></a>';
                                    }else if(cell.getData().ops_requisition_url != ''){
                                        // Settled against a requisition in the Operations system. Same
                                        // briefcase, because to the reader it means the same thing —
                                        // this money is spoken for — only the destination differs.
                                        html += '<a href="'+cell.getData().ops_requisition_url+'" title="Requisition '+cell.getData().ops_requisition_ref+'" class="text-success mr-2" style="position: relative; top: -1px;"><i data-lucide="briefcase" class="w-4 h-4"></i></a>';
                                    }
                                    if(cell.getData().has_assets != ''){
                                        html += '<span class="text-success mr-2" style="position: relative; top: -1px;"><i data-lucide="package-check" class="w-4 h-4"></i></span>';
                                    }
                                    html += cell.getData().transaction_code;
                                    if(cell.getData().connected == 1){
                                        html += '<a href="'+route('reports.accounts.transaction.connection', cell.getData().id)+'" class="text-success ml-2" style="position: relative; top: -1px;"><svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" data-lucide="arrow-right-left" class="lucide lucide-arrow-right-left w-4 h-4"><path d="m16 3 4 4-4 4"></path><path d="M20 7H4"></path><path d="m8 21-4-4 4-4"></path><path d="M4 17h16"></path></svg></a>';
                                    }
                                    if(cell.getData().has_payments == 1){
                                        html += '<a href="'+route('agent.management.remittances.payment.details', cell.getData().id)+'" class="text-text-danger ml-2" style="position: relative; top: -1px;"><svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#b91c1c" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" data-lucide="arrow-right-left" class="lucide lucide-arrow-right-left w-4 h-4"><path d="m16 3 4 4-4 4"></path><path d="M20 7H4"></path><path d="m8 21-4-4 4-4"></path><path d="M4 17h16"></path></svg></a>';
                                    }
                                html += '</div>';
                            html += '</div>';
                        return html;
                    }
                },
                {
                    title: "Details",
                    field: "detail",
                    headerHozAlign: "left",
                    /* Details and Category were the only two columns without a
                       width, so fitColumns split the leftover space equally
                       between them — giving a 25-character category label the
                       same room as a 150-character narrative. The slack is
                       shared 3:1 instead, and each keeps a floor so neither
                       collapses on a narrow screen. */
                    minWidth: 260,
                    widthGrow: 3,
                    formatter(cell, formatterParams) { 
                        var html = '<div class="relative">';
                                var txts = '';
                                if(cell.getData().detail != ''){
                                    txts += cell.getData().detail;
                                    //html += '<div class="whitespace-normal">'+cell.getData().detail+'</div>';
                                }
                                if(cell.getData().description != '' || cell.getData().invoice_no != ''){
                                    //html += '<div class="whitespace-normal">';
                                        //html += (cell.getData().invoice_no != '' ? cell.getData().invoice_no : '');
                                        txts += (cell.getData().invoice_no != '' ? cell.getData().invoice_no : '');

                                        //html += (cell.getData().invoice_no != '' && cell.getData().description != '' ? ' - ' : '');
                                        txts += (cell.getData().invoice_no != '' && cell.getData().description != '' ? ' - ' : '');
                                        //html += (cell.getData().description != '' ? cell.getData().description : '');
                                        txts += (cell.getData().description != '' && is_auditor == 0 ? cell.getData().description : '');
                                    //html += '</div>';
                                }
                                if(txts.length > 150){
                                    html += '<div class="whitespace-normal">';
                                        html += txts.substr(0, 150);
                                        html += '<span class="showHidTexts hidden">'+txts+'</span>';
                                        html += '&nbsp;&nbsp;<a href="javascript:void(0);" class="text-primary showMoreLess font-medium">Show More</a>';
                                    html +='</div>';
                                }else{
                                    html += '<div class="whitespace-normal">'+txts+'</div>';
                                }
                                //html += '<div class="whitespace-normal">'+txts+'</div>';
                            html += '</div>';
                        return html;
                    }
                },
                {
                    title: "Category",
                    field: "acc_category_id",
                    headerHozAlign: "left",
                    /* Fits the common labels on one line and wraps the few long
                       ones — "Staff Salary (Omniscient - Sub-contractor)" is the
                       longest of the 112 — rather than holding open a column
                       wide enough for an outlier nobody reads most days. */
                    minWidth: 180,
                    maxWidth: 300,
                    widthGrow: 1,
                    formatter(cell, formatterParams) { 
                        var html = '';
                        if(cell.getData().transfer_bank_id > 0 && cell.getData().transaction_type == 2){
                            html += '<div class="relative">';
                                html += '<div class="font-medium whitespace-normal">';
                                    if(cell.getData().flow == 0){
                                        html += '<span class="btn btn-linkedin p-0 rounded-0 mr-2"><i data-lucide="arrow-right" class="w-3 h-3"></i></span>';
                                    }else if(cell.getData().flow == 1){
                                        html += '<span class="btn btn-linkedin p-0 rounded-0 mr-2"><i data-lucide="arrow-left" class="w-3 h-3"></i></span>';
                                    }
                                    html += cell.getData().transfer_bank_name
                                html += '</div>';
                            html += '</div>';
                        }else if(cell.getData().acc_category_id > 0){
                            html += '<div class="relative">';
                                html += '<div class="font-medium whitespace-normal"><span class="acc-st__dot" style="background: '+accCategoryDot(cell.getData().category_name)+';"></span>'+cell.getData().category_name+'</div>';
                            html += '</div>';
                        }
                        return html;
                    }
                },
                {
                    title: "Withdrawl",
                    field: "out",
                    headerHozAlign: "right",
                    hozAlign: "right",
                    headerSort: false,
                    width: '140',
                    formatter(cell, formatterParams) { 
                        var html = '';
                        if(cell.getData().flow == 1){
                            html = '<div class="block relative">';
                                html += '<div class="font-medium whitespace-nowrap">'+cell.getData().transaction_amount+'</div>';
                            html += '</div>';
                        }
                        return html;
                    }
                },
                {
                    title: "Deposit",
                    field: "in",
                    headerHozAlign: "right",
                    hozAlign: "right",
                    headerSort: false,
                    width: '140',
                    formatter(cell, formatterParams) { 
                        var html = '';
                        if(cell.getData().flow != 1){
                            html = '<div class="block relative">';
                                html += '<div class="font-medium whitespace-nowrap">'+cell.getData().transaction_amount+'</div>';
                            html += '</div>';
                        }
                        return html;
                    }
                },
                {
                    title: "Balance",
                    field: "balance",
                    headerHozAlign: "right",
                    hozAlign: "right",
                    headerSort: false,
                    width: '140',
                    visible: (queryStr == '' ? true : false),
                    formatter(cell, formatterParams) { 
                        var html = '<div class="block relative">';
                                html += '<div class="font-medium whitespace-nowrap">'+cell.getData().balance+'</div>';
                            html += '</div>';
                        return html;
                    }
                },
            ],
            renderComplete() {
                createIcons({
                    icons,
                    "stroke-width": 1.5,
                    nameAttr: "data-lucide",
                });
                const columnLists = this.getColumns();
                if (columnLists.length > 0) {
                    const lastColumn = columnLists[columnLists.length - 1];
                    const currentWidth = lastColumn.getWidth();
                    lastColumn.setWidth(currentWidth - 1);
                }
            }
        });

        // Redraw table onresize
        window.addEventListener("resize", () => {
            tableContent.redraw();
            createIcons({
                icons,
                "stroke-width": 1.5,
                nameAttr: "data-lucide",
            });
        });

        // Export
        $("#tabulator-export-csv").on("click", function (event) {
            tableContent.download("csv", "data.csv");
        });

        $("#tabulator-export-xlsx").on("click", function (event) {
            window.XLSX = xlsx;
            tableContent.download("xlsx", "data.xlsx", {
                sheetName: "Status Details",
            });
        });

        // Print
        $("#tabulator-print").on("click", function (event) {
            tableContent.print();
        });
    };
    return {
        init: function () {
            _tableGen();
        },
    };
})();

(function(){
    if ($("#storageTransList").length) {
        // Init Table
        storageTransList.init();

        // Filter function
        function filterHTMLForm() {
            storageTransList.init();
        }


        // On click go button
        $("#tabulator-html-filter-go").on("click", function (event) {
            filterHTMLForm();
        });

        // On reset filter form
        $("#tabulator-html-filter-reset").on("click", function (event) {
            $("#query").val("");
            $("#status").val("1");
            filterHTMLForm();
        });

        $('#searchTransaction').on('keyup paste', function(){
            let $theInput = $(this);
            let theQuery = $theInput.val();
            if(theQuery.length > 0){
                $('#storageExportBtn').fadeIn();
            }else{
                $('#storageExportBtn').fadeOut();
            }
            storageTransList.init();
        });

        const descriptionShowHideModal = tailwind.Modal.getOrCreateInstance(document.querySelector("#descriptionShowHideModal"));
        document.getElementById('descriptionShowHideModal').addEventListener('hidden.tw.modal', function(event){
            $('#descriptionShowHideModal .modal-body').html('');
        });

        $('#storageTransList').on('click', '.showMoreLess', function(e){
            e.preventDefault();
            var $theLink = $(this);
            var fullText = $theLink.siblings('.showHidTexts').html();

            descriptionShowHideModal.show();
            document.getElementById("descriptionShowHideModal").addEventListener("shown.tw.modal", function (event) {
                $("#descriptionShowHideModal .modal-body").html(fullText);
            }); 
        });


    }

    let accTomOptions = {
        plugins: {
            dropdown_input: {}
        },
        placeholder: 'Search Here...',
        dropdownParent: 'body',
        dropdownClass: 'ts-dropdown lcc-tom-float',
        //persist: false,
        create: false,
        allowEmptyOption: true,
        onDelete: function (values) {
            return confirm( values.length > 1 ? "Are you sure you want to remove these " + values.length + " items?" : 'Are you sure you want to remove "' +values[0] +'"?' );
        },
    };

    let accTomOptionsMul = {
        dropdownParent: 'body',
        dropdownClass: 'ts-dropdown lcc-tom-float',
        
        ...accTomOptions,
        plugins: {
            ...accTomOptions.plugins,
            remove_button: {
                title: "Remove this item",
            },
        }
    };


    let acc_category_id_in = new TomSelect('#acc_category_id_in', accTomOptions);
    let acc_category_id_out = new TomSelect('#acc_category_id_out', accTomOptions);
    let acc_bank_id = new TomSelect('#acc_bank_id', accTomOptions);
    
    const successModal = tailwind.Modal.getOrCreateInstance(document.querySelector("#successModal"));
    const confirmModal = tailwind.Modal.getOrCreateInstance(document.querySelector("#confirmModal"));

    $('#successModal .successCloser').on('click', function(e){
        e.preventDefault();
        if($(this).attr('data-action') == 'RELOAD'){
            window.location.reload();
        }else{
            successModal.hide();
        }
    })



    $('#income').on('keyup paste change', function(){
        $('#expense').val('');
    });
    $('#expense').on('keyup paste change', function(){
        $('#income').val('');
    });

    $('#trans_type').on('change', function(e){
        let $trans_type = $(this);
        let trans_type = $trans_type.val();

        if(trans_type == 2){
            $('#acc_category_label').text('Storage');
            $('#acc_category_id_in_wrap, #acc_category_id_out_wrap').fadeOut('fast', function(){
                $('#acc_bank_id_wrap').fadeIn();
                acc_bank_id.clear(true);
                acc_category_id_in.clear(true);
                acc_category_id_out.clear(true);
            });
        }else if(trans_type == 1){
            $('#acc_category_label').text('Category');
            $('#acc_category_id_in_wrap, #acc_bank_id_wrap').fadeOut('fast', function(){
                acc_category_id_out.clear(true);
                $('#acc_category_id_out_wrap').fadeIn();
                acc_bank_id.clear(true);
                acc_category_id_in.clear(true);
            });
        }else{
            $('#acc_category_label').text('Category');
            $('#acc_category_id_out_wrap, #acc_bank_id_wrap').fadeOut('fast', function(){
                $('#acc_category_id_in_wrap').fadeIn();
                acc_bank_id.clear(true);
                acc_category_id_in.clear(true);
                acc_category_id_out.clear(true);
            });
        }
    });

    $('#addTransactionToggle').on('click', function(e){
        e.preventDefault();
        let $theBtn = $(this);

        if($theBtn.hasClass('active')){
            $theBtn.removeClass('active');
            $('#storageTransactionForm').fadeOut('fast', function(){
                $('#storageTransactionForm input:not([type="checkbox"]):not("#transaction_date"):not([type="file"]):not([name="storage_id"])').val('');
                $('#transaction_document').val('');
                $('#storageTransactionForm input[type="checkbox"]').prop('checked', true);
                $('#trans_type').val('0');

                $('#acc_category_label').text('Category');
                $('#acc_category_id_out_wrap, #acc_bank_id_wrap').val('').fadeOut();
                $('#acc_category_id_in_wrap').fadeIn();
                acc_bank_id.clear(true);
                acc_category_id_in.clear(true);
                acc_category_id_out.clear(true);

                $('#income').val('');
                $('#expense').val('');
                $('#storageTransactionForm #transaction_id').val('0');
                $('#storageTransactionForm #deleteTransaction').fadeOut().attr('data-id', '0');
                $('#storageTransactionForm #transaction_date').val($('#storageTransactionForm #transaction_date').attr('data-today'));
                $('#storageTransactionForm #is_assets').prop('checked', false);
            })
        }else{
            $theBtn.addClass('active');
            $('#storageTransactionForm').fadeIn();
        }
    });

    // Cancel / close in the form header. Routed through the toggle so the form
    // still gets the full field reset rather than just being hidden.
    $('.acc-st__form-dismiss').on('click', function(e){
        e.preventDefault();
        if($('#addTransactionToggle').hasClass('active')){
            $('#addTransactionToggle').trigger('click');
        }
    });

    $('#storageExportBtn').on('click', function(e){
        e.preventDefault();
        let $theBtn = $(this);
        let queryStr = $('#searchTransaction').val();
        let storage_id = $('#export_storage_id').val();

        if(queryStr != '' && storage_id != ''){
            window.location.href = route('accounts.storage.trans.export', [queryStr, storage_id]);
        }
    })

    $("#storageTransactionForm").on("submit", function (e) {
        e.preventDefault();
        let $form = $(this);
        const form = document.getElementById("storageTransactionForm");
        let theId = $('#storageTransactionForm #transaction_id').val();
        let url = 'accounts.storage.trans.store';
        if(theId != '' && theId != undefined && theId > 0){
            url = 'accounts.storage.trans.update';
        }

        document.querySelector('#storeTransaction').setAttribute('disabled', 'disabled');
        document.querySelector('#storeTransaction svg.acc-st__spinner').style.cssText = 'display: inline-block;';

        let form_data = new FormData(form);
        form_data.append('file', $('#storageTransactionForm input[name="document"]')[0].files[0]); 
        axios({
            method: "post",
            url: route(url),
            data: form_data,
            headers: {
                "X-CSRF-TOKEN": $('meta[name="csrf-token"]').attr("content"),
            },
        }).then((response) => {
            if (response.status == 200) {
                $('#addTransactionToggle').trigger('click');

                let msg = response.data.msg;
                document.querySelector("#storeTransaction").removeAttribute("disabled");
                document.querySelector("#storeTransaction svg.acc-st__spinner").style.cssText = "display: none;";

                successModal.show();
                document.getElementById("successModal").addEventListener("shown.tw.modal", function (event) {
                    $("#successModal .successModalTitle").html("Congratulation!");
                    $("#successModal .successModalDesc").html(msg);
                    $("#successModal .successCloser").attr('data-action', 'NONE');
                });

                setTimeout(function(){
                    successModal.hide();
                    //window.location.reload();
                }, 2000)
            }
            storageTransList.init();
        }).catch((error) => {
            document.querySelector("#storeTransaction").removeAttribute("disabled");
            document.querySelector("#storeTransaction svg.acc-st__spinner").style.cssText = "display: none;";
            if (error.response) {
                if (error.response.status == 422) {
                    for (const [key, val] of Object.entries(error.response.data.errors)) {
                        $(`#storageTransactionForm #${key}`).addClass('border-danger')
                    }
                }else {
                    console.log("error");
                }
            }
        });
    });

    $('#deleteTransaction').on('click', function(e){
        e.preventDefault();
        let $statusBTN = $(this);
        let rowID = $statusBTN.attr('data-id');

        confirmModal.show();
        document.getElementById('confirmModal').addEventListener('shown.tw.modal', function(event){
            $('#confirmModal .confModTitle').html('Are you sure?');
            $('#confirmModal .confModDesc').html('Do you really want to delete these record? If yes then please click on the agree btn.');
            $('#confirmModal .agreeWith').attr('data-id', rowID);
            $('#confirmModal .agreeWith').attr('data-action', 'DELETETRNS');
        });
    });

    $('#confirmModal .agreeWith').on('click', function(){
        let $agreeBTN = $(this);
        let recordID = $agreeBTN.attr('data-id');
        let action = $agreeBTN.attr('data-action');

        $('#confirmModal button').attr('disabled', 'disabled');
        if(action == 'DELETETRNS'){
            axios({
                method: 'delete',
                url: route('accounts.storage.trans.destroy', recordID),
                headers: {'X-CSRF-TOKEN' :  $('meta[name="csrf-token"]').attr('content')},
            }).then(response => {
                if (response.status == 200) {
                    $('#confirmModal button').removeAttr('disabled');
                    confirmModal.hide();

                    successModal.show();
                    document.getElementById('successModal').addEventListener('shown.tw.modal', function(event){
                        $('#successModal .successModalTitle').html('WOW!');
                        $('#successModal .successModalDesc').html('Record successfully deleted from DB.');
                        $("#successModal .successCloser").attr('data-action', 'RELOAD');
                    });

                    setTimeout(function(){
                        successModal.hide();
                        window.location.reload();
                    }, 2000)
                }
            }).catch(error =>{
                console.log(error)
            });
        }
    });

    $('#storageTransList').on('click', '.editTransaction', function(e){
        e.preventDefault();
        var $theLink = $(this);
        var row_id = $theLink.attr('data-id');

        $theLink.css({'opacity' : '.6', 'cursor' : 'not-allowed'});

        axios({
            method: "post",
            url: route('accounts.storage.trans.edit'),
            data: {transaction_id : row_id},
            headers: {'X-CSRF-TOKEN' :  $('meta[name="csrf-token"]').attr('content')},
        }).then(response => {
            if (response.status == 200){
                let row = response.data.res;

                $theLink.css({'opacity' : '1', 'cursor' : 'pointer'});
                
                $('#addTransactionToggle').addClass('active');
                $('#storageTransactionForm').fadeIn('fast', function(){
                    $('#storageTransactionForm #transaction_date').val(row.transaction_date_2);
                    $('#storageTransactionForm #detail').val(row.detail);
                    $('#storageTransactionForm #trans_type').val(row.transaction_type);

                    $('#storageTransactionForm #deleteTransaction').fadeIn().attr('data-id', row.id)
                    if(row.transaction_type == 0){
                        $('#expense').val((row.flow == 1 ? row.transaction_amount : ''));
                        $('#income').val((row.flow == 0 ? row.transaction_amount : ''));

                        $('#acc_category_label').text('Category');
                        $('#acc_category_id_in_wrap').fadeIn();
                        acc_category_id_in.addItem(row.acc_category_id)

                        acc_category_id_out.clear(true);
                        acc_bank_id.clear(true);
                        $('#acc_category_id_out_wrap').fadeOut();
                        $('#acc_bank_id_wrap').fadeOut();

                        $('#storeTransaction').fadeIn();
                    }else if(row.transaction_type == 1){
                        $('#expense').val((row.flow == 1 ? row.transaction_amount : ''));
                        $('#income').val((row.flow == 0 ? row.transaction_amount : ''));

                        $('#acc_category_label').text('Category');
                        acc_category_id_in.clear(true)
                        $('#acc_category_id_in_wrap').fadeOut();
                        $('#acc_category_id_out_wrap').fadeIn();
                        acc_category_id_out.addItem(row.acc_category_id);
                        acc_bank_id.clear(true)
                        $('#acc_bank_id_wrap').fadeOut();

                        $('#storeTransaction').fadeIn();
                    }else if(row.transaction_type == 2){
                        $('#expense').val((row.flow == 1 ? row.transaction_amount : ''));
                        $('#income').val((row.flow == 0 ? row.transaction_amount : ''));

                        $('#acc_category_label').text('Storage');
                        acc_category_id_in.clear(true);
                        acc_category_id_out.clear(true);
                        $('#acc_category_id_in_wrap').fadeOut();
                        $('#acc_category_id_out_wrap').fadeOut();
                        $('#acc_bank_id_wrap').fadeIn();
                        acc_bank_id.addItem(row.transfer_bank_id);

                        $('#storeTransaction').fadeOut();
                    }
                    $('#storageTransactionForm #invoice_no').val(row.invoice_no);
                    $('#storageTransactionForm #invoice_date').val(row.invoice_date);
                    $('#storageTransactionForm #description').val(row.description);
                    if(row.audit_status == 1){
                        $('#storageTransactionForm #audit_status').prop('checked', true);
                    }else{
                        $('#storageTransactionForm #audit_status').prop('checked', false);
                    }
                    if(row.has_assets == 1){
                        $('#storageTransactionForm #is_assets').prop('checked', true);
                    }else{
                        $('#storageTransactionForm #is_assets').prop('checked', false);
                    }
                    $('#storageTransactionForm #transaction_id').val(row.id);
                });
            } 
        }).catch(error => {
            if(error.response){
                $theLink.css({'opacity' : '1', 'cursor' : 'pointer'});
                console.log('error');
            }
        });
    });

    $('#storageTransList').on('click', '.downloadTransDoc', function(e){
        e.preventDefault();
        var $theLink = $(this);
        var row_id = $theLink.attr('data-id');

        $theLink.css({'opacity' : '.6', 'cursor' : 'not-allowed'});

        axios({
            method: "post",
            url: route('accounts.storage.trans.download.link'),
            data: {row_id : row_id},
            headers: {'X-CSRF-TOKEN' :  $('meta[name="csrf-token"]').attr('content')},
        }).then(response => {
            if (response.status == 200){
                let res = response.data.res;
                $theLink.css({'opacity' : '1', 'cursor' : 'pointer'});

                if(res != ''){
                    window.open(res, '_blank');
                }
            } 
        }).catch(error => {
            if(error.response){
                $theLink.css({'opacity' : '1', 'cursor' : 'pointer'});
                console.log('error');
            }
        });
    });


    $('#has_cto_receipts').on('change', function(){
        let $theCheckbox = $(this);
        let $theInputFile = $('#cto_receipts');

        if($theCheckbox.prop('checked')){
            $('.cto_receipts_wrap').fadeIn('fast', function(){
                $theInputFile.val('')
            })
        }else{
            $('.cto_receipts_wrap').fadeOut('fast', function(){
                $theInputFile.val('')
            })
        }
    })

    /* Upload CSV: checked here before the post so a bad pick is answered in the
       modal, next to the field, instead of costing a round trip that redirects
       back to the page with the modal closed and nothing explaining why.

       This is a courtesy, not a control — AccCsvUploadRequest still validates
       the same things server-side. */
    $("#uploadCSVForm").on("submit", function (e) {
        const input = document.getElementById("csv_doc");
        const $err = $(".error-csv_doc");
        const fail = (msg) => {
            e.preventDefault();
            $err.text(msg);
            $(input).addClass("border-danger");
        };

        $err.text("");
        $(input).removeClass("border-danger");

        const file = input && input.files ? input.files[0] : null;

        if (!file) {
            return fail("Choose a CSV file to upload.");
        }

        // Extension, not the browser's MIME guess: Windows reports a .csv as
        // application/vnd.ms-excel whenever Excel owns the file association.
        if (!/\.csv$/i.test(file.name)) {
            return fail("That is not a .csv file — export the statement as CSV and try again.");
        }

        if (file.size === 0) {
            return fail("That file is empty.");
        }

        // Matches the server's upload_max_filesize; a larger file arrives as no
        // file at all, which reads as "required" rather than "too big".
        if (file.size > 20 * 1024 * 1024) {
            return fail("That file is larger than 20MB.");
        }

        if (!document.getElementById("has_cto_receipts").checked) {
            return; // a bank statement: the form posts as it is
        }

        e.preventDefault();
        const receipts = Array.from(document.getElementById("cto_receipts").files);
        const $receiptErr = $(".error-cto_receipts").text("");

        if (!receipts.length) {
            $receiptErr.text("Add the receipts .zip, or turn COT Receipts Upload off.");
            return;
        }
        const wrong = receipts.find((f) => !/\.(zip|pdf|jpe?g|png|txt)$/i.test(f.name));
        if (wrong) {
            $receiptErr.text(wrong.name + " is not a .zip, PDF, JPG, PNG or TXT file.");
            return;
        }
        uploadCotStatement(this, file, receipts);
    });

    /* Capital On Tap receipts: one ZIP of several hundred MB, or many files. PHP takes 20 files a request and
       drops the rest, and a server refuses a request that size, so each file goes up in pieces
       (accounts.csv.receipts.piece) and the form then posts with the upload's id. The CSV is checked first, so
       one that cannot be used is answered before the long part. */
    const COT_PIECE = 5 * 1024 * 1024;
    let cotUploading = false;

    // crypto.randomUUID is missing on plain http sites
    const cotToken = () => {
        const b = crypto.getRandomValues(new Uint8Array(16));
        b[6] = (b[6] & 0x0f) | 0x40;
        b[8] = (b[8] & 0x3f) | 0x80;
        const h = Array.from(b, (n) => n.toString(16).padStart(2, "0")).join("");
        return [h.slice(0, 8), h.slice(8, 12), h.slice(12, 16), h.slice(16, 20), h.slice(20)].join("-");
    };

    let cotAbort = null;

    const cotPost = (name, data) =>
        axios.post(route(name), data, { signal: cotAbort.signal, headers: { "X-CSRF-TOKEN": $('meta[name="csrf-token"]').attr("content"), Accept: "application/json" } });

    async function cotPiece(data) {
        for (let attempt = 1; ; attempt++) {
            try {
                return (await cotPost("accounts.csv.receipts.piece", data)).data.have;
            } catch (error) {
                // An answer about the file itself will not change; a dropped connection or busy server may.
                const status = error.response ? error.response.status : 0;
                if (cotAbort.signal.aborted || attempt >= 4 || (status >= 400 && status < 500 && status !== 429)) throw error;
                await new Promise((resolve) => setTimeout(resolve, attempt * 1500));
            }
        }
    }

    // Cancel stops an upload that is under way; what was sent is cleared by the server.
    document.getElementById("uploadCSVModal").addEventListener("hide.tw.modal", () => cotAbort && cotAbort.abort());

    async function uploadCotStatement(form, csv, receipts) {
        if (cotUploading) return;
        cotUploading = true;
        cotAbort = new AbortController();

        const $btn = $(form).find('button[type="submit"]');
        const progress = form.querySelector("[data-cot-progress]");
        const bar = form.querySelector("[data-cot-bar]");
        const status = form.querySelector("[data-cot-status]");
        const mb = (n) => (n / 1048576).toFixed(n < 10485760 ? 1 : 0);
        const total = receipts.reduce((sum, f) => sum + f.size, 0);
        const token = cotToken();
        const leaving = (event) => { event.preventDefault(); event.returnValue = ""; };

        $btn.prop("disabled", true).find("svg").last().show();
        $(form).find("#csv_doc, #cto_receipts, #has_cto_receipts").css("pointer-events", "none");
        progress.hidden = false;
        progress.classList.remove("is-matching");
        bar.style.width = "0%";
        status.textContent = "Checking the CSV…";
        window.addEventListener("beforeunload", leaving);

        let onCsv = true;
        try {
            const check = new FormData();
            check.append("csv_doc", csv);
            await cotPost("accounts.csv.check", check);
            onCsv = false;

            let sent = 0;
            for (const [index, receipt] of receipts.entries()) {
                let offset = 0;
                while (offset < receipt.size) {
                    const piece = new FormData();
                    piece.append("token", token);
                    piece.append("index", index);
                    piece.append("name", receipt.name);
                    piece.append("offset", offset);
                    piece.append("piece", receipt.slice(offset, offset + COT_PIECE), "piece");
                    const have = await cotPiece(piece);
                    if (cotAbort.signal.aborted) throw new Error("cancelled");
                    sent += have - offset;
                    offset = have;
                    bar.style.width = (sent / total) * 100 + "%";
                    status.textContent = "Uploading receipts: " + mb(sent) + " of " + mb(total) + " MB";
                }
            }

            progress.classList.add("is-matching");
            status.textContent = "Matching receipts to transactions. This can take a minute…";
            form.querySelector('[name="receipt_upload"]').value = token;
            document.getElementById("cto_receipts").disabled = true; // already on the server
            window.removeEventListener("beforeunload", leaving);
            form.submit();
        } catch (error) {
            const data = (error.response && error.response.data) || {};
            const first = data.errors ? Object.values(data.errors)[0][0] : data.message;
            const signedOut = error.response && [401, 419].includes(error.response.status);
            $(onCsv ? ".error-csv_doc" : ".error-cto_receipts").text(
                cotAbort.signal.aborted ? "" : signedOut ? "You have been signed out. Reload the page and sign in again." : (error.response && error.response.status === 422 && first) || "The upload did not finish. Please try again."
            );
            window.removeEventListener("beforeunload", leaving);
            progress.hidden = true;
            $btn.prop("disabled", false).find("svg").last().hide();
            $(form).find("#csv_doc, #cto_receipts, #has_cto_receipts").css("pointer-events", "");
            cotUploading = false;
        }
    }

})()