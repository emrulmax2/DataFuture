/*
 * Class Plan Tree View.
 *
 * The tree is lazy — four levels, each fetched when its parent opens:
 *   academic year -> term -> course -> group
 * Picking a group replaces the right-hand panel with server-rendered markup
 * from `plans.tree.get.module`, which brings the detail table's host with it.
 *
 * Every endpoint, parameter name and CSS hook the server depends on is
 * unchanged from the legacy `plan-tree.js`; only the markup around them is new.
 */

import IMask from "imask";
import Litepicker from "litepicker";
import Tabulator from "tabulator-tables";
import TomSelect from "tom-select";
import {
    PAGINATION_LANGS,
    PAGINATION_SIZES,
    clearErrors,
    createRangePainter,
    csrfHeaders,
    hideConfirm,
    openConfirm,
    paintCount,
    paintErrors,
    refreshIcons,
    setBusy,
    showSuccess,
    wireConfirmReset,
    wireResize,
} from "./course-table-kit";

const TABLE_ID = "#classPlanTreeListTable";

(function () {
    const layout = document.querySelector(".cm-treelayout");
    if (!layout) return;

    const result = layout.querySelector("[data-cm-tree-result]");
    const notice = layout.querySelector("[data-cm-tree-notice]");

    let table = null;
    let lastTotal = null;

    const getTable = () => table;
    const paintRange = createRangePainter(TABLE_ID, getTable, () => lastTotal);

    /* ------------------------------------------------------------------ *
     * Tree
     * ------------------------------------------------------------------ */

    const spin = (row, on) => {
        const el = row.querySelector("[data-cm-tree-spin]");
        if (el) el.hidden = !on;
    };

    const mark = (row, open) => {
        const el = row.querySelector("[data-cm-mark]");
        if (el && !el.classList.contains("cm-tree__mark--leaf")) el.textContent = open ? "−" : "+";
    };

    /** Closing a branch drops its children, so reopening always refetches. */
    function collapse(item) {
        const child = item.querySelector(":scope > .cm-tree__child");
        if (child) child.remove();

        item.classList.remove("is-open");
        mark(item.querySelector(":scope > .cm-tree__row"), false);
    }

    /**
     * Opens one branch. `payload` is the parameter set that level's endpoint
     * expects — the names differ between them, so each caller passes its own.
     */
    function expand(row, routeName, payload) {
        const item = row.closest(".cm-tree__item");

        if (item.classList.contains("is-open")) {
            collapse(item);

            return;
        }

        spin(row, true);
        axios({ method: "post", url: route(routeName), data: payload, headers: csrfHeaders() })
            .then((response) => {
                spin(row, false);
                item.insertAdjacentHTML("beforeend", response.data.htm || "");
                item.classList.add("is-open");
                mark(row, true);
                refreshIcons();
            })
            .catch(() => {
                spin(row, false);
                showSuccess("Something went wrong", "That branch could not be opened. Please try again.", "warn");
            });
    }

    $(layout).on("click", ".academicYear", function () {
        expand(this, "plans.tree.get.semester", { academicyear: this.getAttribute("data-yearid") });
    });

    $(layout).on("click", ".theTerm", function () {
        expand(this, "plans.tree.get.courses", {
            academicYearId: this.getAttribute("data-yearid"),
            attendanceSemester: this.getAttribute("data-attendanceSemester"),
        });
    });

    $(layout).on("click", ".theCourse", function () {
        expand(this, "plans.tree.get.groups", {
            academicYearId: this.getAttribute("data-yearid"),
            attendanceSemester: this.getAttribute("data-attendanceSemester"),
            courseId: this.getAttribute("data-courseid"),
        });
    });

    // The leaf. Loads the right-hand panel rather than another tree level.
    $(layout).on("click", ".theGroup", function () {
        const row = this;

        layout.querySelectorAll(".cm-tree__line.is-active").forEach((el) => el.classList.remove("is-active"));
        layout.querySelectorAll(".theGroup").forEach((el) => el.classList.remove("is-active"));
        row.classList.add("is-active");
        // The fill lives on the line so it covers the tools as well as the row.
        row.closest(".cm-tree__line").classList.add("is-active");
        spin(row, true);

        axios({
            method: "post",
            url: route("plans.tree.get.module"),
            data: {
                academicYearId: row.getAttribute("data-yearid"),
                attendancesemester: row.getAttribute("data-attendanceSemester"),
                courseId: row.getAttribute("data-courseid"),
                groupId: row.getAttribute("data-groupid"),
            },
            headers: csrfHeaders(),
        })
            .then((response) => {
                spin(row, false);
                result.innerHTML = response.data.htm || "";
                result.hidden = false;
                if (notice) notice.hidden = true;
                refreshIcons();
                buildTable();
            })
            .catch(() => {
                spin(row, false);
                showSuccess("Something went wrong", "That group could not be opened. Please try again.", "warn");
            });
    });

    /* The rail button hides the module menu, giving the tree and the detail the
     * full width. The choice sticks, because anyone working through a deep tree
     * wants it to stay that way between groups. */
    const NAV_KEY = "cm-tree-nav-hidden";

    function paintNav() {
        const hidden = layout.classList.contains("is-navhidden");
        const icon = layout.querySelector("[data-cm-rail-icon]");
        const btn = layout.querySelector("[data-cm-nav-toggle]");

        if (icon) {
            icon.innerHTML = hidden ? '<path d="M9 18l6-6-6-6"></path>' : '<path d="M15 18l-6-6 6-6"></path>';
        }
        if (btn) btn.setAttribute("title", hidden ? "Show the menu" : "Hide the menu");
    }

    if (window.localStorage && window.localStorage.getItem(NAV_KEY) === "1") {
        layout.classList.add("is-navhidden");
    }
    paintNav();

    $(layout).on("click", "[data-cm-nav-toggle]", function () {
        layout.classList.toggle("is-navhidden");
        paintNav();

        if (window.localStorage) {
            window.localStorage.setItem(NAV_KEY, layout.classList.contains("is-navhidden") ? "1" : "0");
        }

        // Tabulator sizes to its container, so it has to be told.
        if (table) table.redraw(true);
    });

    /* ------------------------------------------------------------------ *
     * Visibility — per term, course or group
     * ------------------------------------------------------------------ */

    $(layout).on("click", ".visibilityBtn", function (event) {
        event.stopPropagation();

        const btn = this;
        const next = btn.getAttribute("data-visibility");

        btn.setAttribute("disabled", "disabled");
        axios({
            method: "post",
            url: route("plans.update.visibility"),
            data: {
                academicYearId: btn.getAttribute("data-yearid"),
                attendanceSemester: btn.getAttribute("data-attendanceSemester"),
                courseId: btn.getAttribute("data-courseid"),
                groupId: btn.getAttribute("data-groupid"),
                visibility: next,
            },
            headers: csrfHeaders(),
        })
            .then(() => {
                btn.removeAttribute("disabled");

                // The class is the state the server and the next render read.
                const on = String(next) === "1";
                btn.classList.toggle("visibility_1", on);
                btn.classList.toggle("visibility_0", !on);
                btn.setAttribute("data-visibility", on ? 0 : 1);
                btn.setAttribute("title", on ? "Visible to students" : "Hidden from students");

                // The glyph has to follow the state — only the colour was
                // changing, so a hidden branch kept showing an open eye.
                const svg = btn.querySelector("svg");
                if (svg) {
                    svg.innerHTML = on
                        ? '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7z"></path><circle cx="12" cy="12" r="3"></circle>'
                        : '<path d="M9.9 4.24A9.1 9.1 0 0 1 12 4c7 0 10 8 10 8a18 18 0 0 1-2.16 3.19M6.61 6.61A18 18 0 0 0 2 12s3 8 10 8a9 9 0 0 0 5.39-1.61M2 2l20 20M14.12 14.12a3 3 0 1 1-4.24-4.24"></path>';
                }
            })
            .catch(() => {
                btn.removeAttribute("disabled");
                showSuccess("Something went wrong", "The visibility could not be changed.", "warn");
            });
    });

    /* ------------------------------------------------------------------ *
     * Detail table
     * ------------------------------------------------------------------ */

    function scope() {
        const host = document.querySelector(TABLE_ID);

        return host
            ? {
                  // `courses`, not `course` — the name the endpoint reads.
                  courses: host.getAttribute("data-course"),
                  attendanceSemester: host.getAttribute("data-attendanceSemester"),
                  group: host.getAttribute("data-group"),
                  year: host.getAttribute("data-year"),
              }
            : {};
    }

    function syncBulkButtons() {
        const n = table ? table.getSelectedRows().length : 0;

        ["#generateDaysBtn", "#bulkCommunication"].forEach((sel) => {
            const btn = document.querySelector(sel);
            if (btn) btn.hidden = n === 0;
        });
    }

    /**
     * The generated-days count, as an obvious link out to the dates page. It
     * was a bare number before — correct, but nothing said it could be opened.
     */
    function daysLink(count, planId) {
        const n = Number(count) || 0;

        if (!n) return '<span class="cm-treedays__zero">No days</span>';

        return (
            `<a class="cm-treedays__link" href="${route("plan.dates", planId)}" title="View the generated class days">` +
            '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M8 2v4M16 2v4M3 10h18"></path><rect x="3" y="4" width="18" height="18" rx="2"></rect></svg>' +
            `${n} ${n === 1 ? "day" : "days"}` +
            '<svg class="cm-treedays__go" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M7 17L17 7M7 7h10v10"></path></svg>' +
            "</a>"
        );
    }

    /** One side of the row: days count, day, time and tutor, stacked. */
    function stack(daysLabel, day, time, tutor) {
        return (
            '<span class="cm-treedays">' +
            `<span class="cm-treedays__count">${daysLabel}</span>` +
            `<span class="cm-treedays__day">${day || ""}</span>` +
            `<span class="cm-treedays__time">${time || ""}</span>` +
            `<span class="cm-treedays__tutor">${tutor || ""}</span>` +
            "</span>"
        );
    }

    function buildTable() {
        if (!document.querySelector(TABLE_ID)) return;

        table = new Tabulator(TABLE_ID, {
            ajaxURL: route("plans.tree.list"),
            ajaxParams: scope(),
            ajaxFiltering: true,
            ajaxSorting: false,
            pagination: "remote",
            paginationSize: 10,
            paginationSizeSelector: PAGINATION_SIZES,
            layout: "fitColumns",
            responsiveLayout: "collapse",
            placeholder: "No class plans found",
            langs: PAGINATION_LANGS,
            selectable: true,
            selectableCheck: (row) => row.getData().id > 0,
            ajaxResponse(url, params, response) {
                lastTotal = typeof response.total === "number" ? response.total : null;
                paintCount(lastTotal);

                return response;
            },
            columns: [
                {
                    formatter: "rowSelection",
                    titleFormatter: "rowSelection",
                    hozAlign: "left",
                    headerHozAlign: "left",
                    width: 58,
                    headerSort: false,
                    cssClass: "cm-cell--check",
                    cellClick(e, cell) {
                        cell.getRow().toggleSelect();
                    },
                },
                {
                    // A theory plan and its tutorial are one row, so the id cell
                    // shows the pair.
                    title: "ID",
                    field: "id",
                    headerSort: false,
                    width: 100,
                    cssClass: "cm-cell--nowrap",
                    formatter(cell) {
                        const d = cell.getData();

                        return d.child_id > 0 ? `${d.id}&nbsp;-&nbsp;${d.child_id}` : String(d.id);
                    },
                },
                {
                    // Grows at twice the rate of the others rather than taking
                    // every spare pixel, which is what left it enormous while
                    // the columns beside it stayed cramped.
                    title: "Module",
                    field: "module",
                    headerSort: false,
                    headerHozAlign: "left",
                    widthGrow: 1,
                    minWidth: 128,
                    variableHeight: true,
                    cssClass: "cm-cell--wrap",
                    formatter(cell) {
                        const d = cell.getData();

                        return (
                            '<span class="cm-treemod">' +
                            (d.class_type
                                ? `<span class="cm-treemod__type" data-cm-type="${String(d.class_type).toLowerCase()}"><span class="cm-treemod__dot"></span>${d.class_type}</span>`
                                : "") +
                            `<span class="cm-planlink">${d.module || ""}</span>` +
                            "</span>"
                        );
                    },
                },
                {
                    title: "No of Student",
                    field: "on_of_student",
                    headerSort: false,
                    headerHozAlign: "left",
                    widthGrow: 1,
                    minWidth: 80,
                    formatter(cell) {
                        return `<button type="button" class="cm-linkbtn assignedStudents" data-id="${cell.getData().id}">${cell.getValue() || ""}</button>`;
                    },
                },
                {
                    title: "Theory / Seminer Days",
                    field: "dates",
                    headerSort: false,
                    headerHozAlign: "left",
                    widthGrow: 1,
                    minWidth: 138,
                    variableHeight: true,
                    cssClass: "cm-cell--stack",
                    formatter(cell) {
                        const d = cell.getData();

                        return (
                            stack(daysLink(d.dates, d.id), d.day, d.time, d.tutor) +
                            `<button type="button" class="cm-pillbtn cm-treedays__edit editPlanBtn" data-id="${d.id}"><i data-lucide="pencil"></i>Edit Plan</button>`
                        );
                    },
                },
                {
                    title: "Tutorial Days",
                    field: "tutorial",
                    headerSort: false,
                    headerHozAlign: "left",
                    widthGrow: 1,
                    minWidth: 138,
                    variableHeight: true,
                    cssClass: "cm-cell--stack",
                    formatter(cell) {
                        const d = cell.getData();
                        const t = d.tutorial;

                        // Only a theory plan that is itself a parent and has no
                        // tutorial yet can gain one — a seminar never does, and a
                        // row that is already a tutorial cannot own another.
                        if (!t || !d.child_id) {
                            if (d.class_type === "Theory" && d.parent_id == 0) {
                                return (
                                    `<button type="button" class="cm-pillbtn cm-treedays__edit cm-treedays__add editTutorialBtn" data-theory="${d.id}" data-tutorial="0">` +
                                    '<i data-lucide="plus"></i>Add Tutorial</button>'
                                );
                            }

                            return '<span class="cm-treedays__none">—</span>';
                        }

                        return (
                            stack(daysLink(t.dates, d.child_id), t.day, t.time, d.personalTutor) +
                            `<button type="button" class="cm-pillbtn cm-treedays__edit editTutorialBtn" data-theory="${d.id}" data-tutorial="${d.child_id}"><i data-lucide="pencil"></i>Edit Tutorial</button>`
                        );
                    },
                },
                {
                    title: "Results",
                    field: "id",
                    headerSort: false,
                    hozAlign: "right",
                    headerHozAlign: "right",
                    widthGrow: 1,
                    minWidth: 150,
                    formatter(cell) {
                        const d = cell.getData();
                        if (d.deleted_at) return "";

                        const done = d.submissionDone === "Yes";
                        let out = "";

                        // Both of these are links out to the results area — the
                        // label turns on whether the submission is in, not on
                        // whether the row has a tutorial.
                        if (d.uploadAssesment == 1) {
                            out +=
                                `<a class="cm-pillbtn ${done ? "" : "cm-pillbtn--gold"}" href="${route("results-staff-submission.show", d.id)}">` +
                                `<i data-lucide="${done ? "eye" : "upload"}"></i>${done ? "View Result" : "Upload Submission"}</a>`;
                        }

                        if (d.submissionAvailable == 1 && !done) {
                            out += `<a class="cm-pillbtn cm-pillbtn--view" href="${route("result.comparison", d.id)}"><i data-lucide="file-text"></i>View Submission</a>`;
                        }

                        return `<span class="cm-treeresults">${out}</span>`;
                    },
                },
            ],
            rowSelectionChanged: syncBulkButtons,
            renderComplete() {
                refreshIcons();
                paintRange();
                // fitColumns leaves a sub-pixel overflow that shows as a
                // horizontal scrollbar; every table in this module trims the
                // last column by 1px to absorb it.
                const cols = this.getColumns();
                if (cols.length > 0) {
                    const last = cols[cols.length - 1];
                    last.setWidth(last.getWidth() - 1);
                }
            },
        });

        wireResize(getTable);
    }

    /* ------------------------------------------------------------------ *
     * Generate days / bulk communication
     * ------------------------------------------------------------------ */

    /** The ids of the ticked rows — what both buttons act on. */
    const selectedPlanIds = () => (table ? table.getSelectedData().map((r) => r.id) : []);

    const noSelection = () =>
        showSuccess(
            "Nothing selected",
            "Tick at least one class plan in the table first.",
            "warn"
        );

    $(layout).on("click", "#generateDaysBtn", function () {
        const ids = selectedPlanIds();
        if (!ids.length) return noSelection();

        openConfirm({
            id: ids.join(","),
            action: "GENERATE",
            title: "Generate class days?",
            message: `Class days will be generated across the term for ${ids.length} selected ${ids.length === 1 ? "plan" : "plans"}.`,
            confirmLabel: "Yes, generate",
            tone: "restore",
        });
    });

    /* This one leaves the tree. `bulk.communication` is
     * `bulk-communication/communication/{classplans}` — the ids are a required
     * route segment, not a query string, and `BulkCommunicationController::list`
     * splits them on "-". A query string against a parameterless route() call
     * could never have resolved. */
    $(layout).on("click", "#bulkCommunication", function () {
        const ids = selectedPlanIds();
        if (!ids.length) return noSelection();

        window.location.href = route("bulk.communication", ids.join("-"));
    });

    wireConfirmReset();

    $("#confirmModal .agreeWith").on("click", function () {
        if ($(this).attr("data-action") !== "GENERATE") return;

        const ids = String($(this).attr("data-id")).split(",");

        setBusy("#generateDaysBtn", true);
        axios({
            method: "post",
            url: route("plan.dates.generate"),
            data: { classPlansIds: ids },
            headers: csrfHeaders(),
        })
            .then((response) => {
                setBusy("#generateDaysBtn", false);
                hideConfirm();
                showSuccess(response.data.title || "Done", response.data.Message || "The class days were generated.");
                buildTable();
            })
            .catch((error) => {
                setBusy("#generateDaysBtn", false);
                hideConfirm();

                const payload = error.response ? error.response.data : null;
                showSuccess(
                    (payload && payload.title) || "Something went wrong",
                    (payload && payload.Message) || "The class days could not be generated.",
                    "warn"
                );
            });
    });

    /* ------------------------------------------------------------------ *
     * Modals
     * ------------------------------------------------------------------ */

    const modal = (id) => tailwind.Modal.getOrCreateInstance(document.querySelector(`#${id}`));

    // Masks and pickers are bound once; the fields live in the page, not in the
    // panel the tree replaces.
    $(".treeTimeField").each(function () {
        IMask(this, {
            overwrite: true,
            autofix: true,
            mask: "HH:MM",
            blocks: {
                HH: { mask: IMask.MaskedRange, placeholderChar: "HH", from: 0, to: 23, maxLength: 2 },
                MM: { mask: IMask.MaskedRange, placeholderChar: "MM", from: 0, to: 59, maxLength: 2 },
            },
        });
    });

    document.querySelectorAll(".treeDateField").forEach((input) => {
        new Litepicker({
            element: input,
            autoApply: true,
            singleMode: true,
            numberOfColumns: 1,
            numberOfMonths: 1,
            format: "DD-MM-YYYY",
            dropdowns: { minYear: 1900, maxYear: 2050, months: true, years: true },
        });
    });

    /* ------------------------------------------------------------------ *
     * Searchable selects
     * ------------------------------------------------------------------ */

    /* The settings the builder screen already uses, so the two read alike. The
     * dropdown is re-parented to <body> because `.cm-modal` clips its overflow,
     * and there is deliberately no `dropdown_input` plugin: without it the
     * control itself is the search field, which is one fewer moving part and
     * matches the people pickers further down this file. */
    const TOM_OPTIONS = {
        placeholder: "Select",
        dropdownParent: "body",
        dropdownClass: "ts-dropdown cm-tom-dropdown",
        allowEmptyOption: true,
        // 157 staff; the default cap of 50 would hide most of them until the
        // user typed, which reads as a broken list.
        maxOptions: 500,
    };

    /**
     * A person's row: their picture, then their name.
     *
     * The photo and the chip that stands in for it both arrive as data
     * attributes on the <option> — TomSelect copies an option's whole dataset
     * onto the record it renders from — so nothing here has to be looked up.
     *
     * The element handed back *becomes* the option (or the item): TomSelect
     * stamps its own class onto whatever a renderer returns. `.option` is
     * display:block in this module's skin, so the picture and the name are laid
     * out by a child of the root rather than by the root — putting the flex on
     * the root is what left the two stacked.
     *
     * `loading="lazy"` earns its place: staff photos are served at whatever
     * size they were uploaded at, and without it every one in the list would be
     * fetched the moment the dropdown opened.
     */
    function personRow(data, escape) {
        const name = escape(data.text || "");

        // "Please Select" has nobody behind it, so it stays plain text rather
        // than opening the list with an empty circle.
        if (!data.value) return `<div class="cm-tsperson cm-tsperson--none">${name}</div>`;

        const face = data.photo
            ? `<img class="cm-tsperson__pic" src="${escape(data.photo)}" alt="" loading="lazy" decoding="async">`
            : `<span class="cm-tsperson__pic cm-tsperson__pic--chip" style="background:${escape(data.color || "#0E5A61")}">${escape(data.initials || "")}</span>`;

        return `<div class="cm-tsperson"><span class="cm-tsperson__row">${face}<span class="cm-tsperson__name">${name}</span></span></div>`;
    }

    const PERSON_OPTIONS = Object.assign({}, TOM_OPTIONS, {
        // Both, so the picture shows in the closed control and not only in the
        // open list.
        render: { option: personRow, item: personRow },
    });

    /* Every picker in the dialogs is searchable. The two multi-selects are
     * absent because they are built on demand, further down, the first time
     * their own modal opens. */
    const PLAIN_SELECTS = ["tp_module_creation_id", "tp_rooms_id", "tp_class_type", "tu_rooms_id", "sync_plan_id"];

    // Both tutor fields draw the person, not just their name.
    const PERSON_SELECTS = ["tp_tutor_id", "tp_personal_tutor_id", "tu_personal_tutor_id"];

    function enhance(ids, options) {
        ids.forEach((id) => {
            const select = document.querySelector(`#${id}`);
            // `select.tomselect` is set by the constructor, so this is safe to
            // run again over one that has already been through it.
            if (select && !select.tomselect) new TomSelect(select, options);
        });
    }

    enhance(PLAIN_SELECTS, TOM_OPTIONS);
    enhance(PERSON_SELECTS, PERSON_OPTIONS);

    /** Sets a picker's value whether or not TomSelect is driving it. */
    function setSelect(id, value) {
        const select = document.querySelector(`#${id}`);
        if (!select) return;

        const next = value == null ? "" : String(value);

        if (select.tomselect) {
            // Silent: the dialog is being filled in, not chosen from, and a
            // change event here would run the tutor-field toggle early.
            select.tomselect.setValue(next, true);
        }

        // Also straight onto the element, because that is what FormData reads.
        // TomSelect writes the selection back itself, but its silent path skips
        // that when the value is not in the list — a room or module retired
        // since the plan was made — which would otherwise leave the previous
        // dialog's option still marked selected and submit it.
        select.value = next;
    }

    /**
     * Replaces a picker's options from server-rendered <option> markup.
     *
     * TomSelect 1.7.8 has no `sync()` — that arrived in v2 — and it rewrites
     * the original select as the selection changes, so dropping fresh markup
     * onto the element leaves the control still showing the previous list. The
     * markup is parsed off-DOM and pushed through the control's own API.
     */
    function fillSelect(id, html) {
        const select = document.querySelector(`#${id}`);
        if (!select) return;

        const ts = select.tomselect;
        if (!ts) {
            $(select).html(html || "");
            return;
        }

        const holder = document.createElement("select");
        holder.innerHTML = html || "";

        // The element itself is refreshed too. TomSelect renders from its own
        // store, but the original select is what FormData reads, and it only
        // ever has options *prepended* to it — left alone it would carry every
        // previous dialog's list as well as this one's.
        select.innerHTML = html || "";

        // clearOptions() keeps whatever is still selected, so the selection has
        // to go first or the last plan's module survives into the next dialog.
        ts.clear(true);
        ts.clearOptions();
        ts.addOption(
            Array.from(holder.options).map((option) =>
                Object.assign({}, option.dataset, { value: option.value, text: option.textContent })
            )
        );
        ts.refreshOptions(false);

        // Read the attribute rather than `option.selected`: a detached select
        // reports its first option as selected whether the server marked it or
        // not, which would quietly pick the wrong plan.
        const chosen = Array.from(holder.options).find((option) => option.hasAttribute("selected"));
        if (chosen) ts.setValue(chosen.value, true);
    }

    /** The day chip rows write into the hidden input the endpoints read. */
    function setPick(name, value) {
        const group = document.querySelector(`[data-cm-optpick="${name}"]`);
        const field = document.querySelector(`#${name}`);
        if (!group || !field) return;

        field.value = value || "";
        group.querySelectorAll("[data-cm-opt]").forEach((btn) => {
            btn.classList.toggle("is-on", btn.getAttribute("data-cm-opt") === value);
        });
    }

    $("[data-cm-optpick]").on("click", "[data-cm-opt]", function () {
        const group = this.closest("[data-cm-optpick]");

        setPick(group.getAttribute("data-cm-optpick"), this.getAttribute("data-cm-opt"));
    });

    /** Which of the seven day columns is set on a plan. */
    const dayOf = (plan) => ["sat", "sun", "mon", "tue", "wed", "thu", "fri"].find((d) => plan[d] == 1) || "";

    /** `class.plan.edit` and friends return dates as stored. */
    function toPickerDate(value) {
        const iso = String(value || "").match(/^(\d{4})-(\d{2})-(\d{2})/);
        if (!iso || iso[1] === "0000") return "";

        return `${iso[3]}-${iso[2]}-${iso[1]}`;
    }

    // Theory is led by the tutor, everything else by the personal tutor.
    function syncTutorFields() {
        const type = $("#tp_class_type").val();
        const isTheory = type === "Theory";

        $(".tpTutorWrap").toggle(isTheory);
        $(".tpPTutorWrap").toggle(!isTheory);
    }

    $("#tp_class_type").on("change", syncTutorFields);

    /* ---- Edit plan --------------------------------------------------- */

    $(layout).on("click", ".editPlanBtn", function () {
        const id = this.getAttribute("data-id");

        axios({ method: "get", url: route("plans.tree.edit", id), headers: csrfHeaders() }).then((response) => {
            const p = response.data.plan;

            clearErrors("#editPlanForm");
            $("#editPlanModal .termName").text(p.term || "—");
            $("#editPlanModal .courseName").text(p.course || "—");
            $("#editPlanModal .groupName").text(p.group || "—");

            fillSelect("tp_module_creation_id", p.modules || "");
            setSelect("tp_rooms_id", p.rooms_id);
            setSelect("tp_class_type", p.class_type);
            setSelect("tp_tutor_id", p.tutor_id);
            setSelect("tp_personal_tutor_id", p.personal_tutor_id);
            $("#tp_start_time").val(p.start_time || "");
            $("#tp_end_time").val(p.end_time || "");
            $("#tp_submission_date").val(toPickerDate(p.submission_date));
            $("#tp_virtual_room").val(p.virtual_room || "");
            $("#tp_note").val(p.note || "");
            setPick("tp_class_day", dayOf(p));

            $('#editPlanForm input[name="id"]').val(id);
            $('#editPlanForm input[name="group_id"]').val(p.group_id || "");
            $('#editPlanForm input[name="module_enrollment_key"]').val(p.module_enrollment_key || "");

            syncTutorFields();
            modal("editPlanModal").show();
        });
    });

    $("#editPlanForm").on("submit", function (event) {
        event.preventDefault();
        clearErrors("#editPlanForm");
        setBusy("#updateTreePlan", true);

        axios({
            method: "post",
            url: route("plans.tree.update"),
            data: new FormData(this),
            headers: csrfHeaders(),
        })
            .then(() => {
                setBusy("#updateTreePlan", false);
                modal("editPlanModal").hide();
                showSuccess("Congratulations!", "The class plan was updated.");
                buildTable();
            })
            .catch((error) => {
                setBusy("#updateTreePlan", false);
                if (error.response && error.response.status === 422) {
                    paintErrors("#editPlanForm", error.response.data.errors || {});
                }
            });
    });

    /* ---- Tutorial ---------------------------------------------------- */

    /* The same dialog adds and edits. `data-tutorial` is 0 on the Add Tutorial
     * button a theory row grows when it has no tutorial yet, and the tutorial's
     * own plan id when there is one — which is also what tells `storeTutorial`
     * whether to insert or update. */
    $(layout).on("click", ".editTutorialBtn", function () {
        // `getTutorial` reads `theory_id` and `tutorial_id`; sending `id` meant
        // it resolved neither and the dialog never opened.
        const theoryId = this.getAttribute("data-theory");
        const tutorialId = this.getAttribute("data-tutorial");
        const isEdit = Number(tutorialId) > 0;

        axios({
            method: "post",
            url: route("plans.tree.get.tutorial"),
            data: { theory_id: theoryId, tutorial_id: tutorialId },
            headers: csrfHeaders(),
        }).then((response) => {
            const p = response.data.plan;

            clearErrors("#tutorialDetailsForm");
            $("[data-cm-tutorial-title]").text(isEdit ? "Edit Tutorial" : "Add Tutorial");
            $("#tutorialDetailsModal .tuTermName").text(p.term || "—");
            $("#tutorialDetailsModal .tuCourseName").text(p.course || "—");
            $("#tutorialDetailsModal .tuGroupName").text(p.group || "—");
            $("#tutorialDetailsModal .tuModuleName").text(p.module || "—");
            $("#tutorialDetailsModal .tuVenueName").text(p.venue || "—");

            setSelect("tu_rooms_id", p.rooms_id);
            $("#tu_start_time").val(p.start_time || "");
            $("#tu_end_time").val(p.end_time || "");
            $("#tu_virtual_room").val(p.virtual_room || "");
            $("#tu_note").val(p.note || "");
            setPick("tu_class_day", dayOf(p));

            // `personal_tutor_id` is the tutorial's own; `pt_id` is the parent
            // theory's, which seeds a tutorial that does not have one yet.
            setSelect("tu_personal_tutor_id", p.personal_tutor_id || p.pt_id);

            // `tutorial_id` decides insert vs update, so it is the button's own
            // attribute and nothing else. It used to fall back to `pt_id`, which
            // is the personal tutor's *user* id — on Add that made `storeTutorial`
            // run `Plan::where('id', <user id>)->update(...)`, overwriting an
            // unrelated plan (or silently matching nothing) instead of inserting.
            $('#tutorialDetailsForm input[name="theory_id"]').val(theoryId);
            $('#tutorialDetailsForm input[name="tutorial_id"]').val(isEdit ? tutorialId : 0);

            modal("tutorialDetailsModal").show();
        });
    });

    $("#tutorialDetailsForm").on("submit", function (event) {
        event.preventDefault();
        clearErrors("#tutorialDetailsForm");
        setBusy("#storeTreeTutorial", true);

        axios({
            method: "post",
            url: route("plans.tree.store.tutorial"),
            data: new FormData(this),
            headers: csrfHeaders(),
        })
            .then(() => {
                setBusy("#storeTreeTutorial", false);
                modal("tutorialDetailsModal").hide();
                showSuccess("Congratulations!", "The tutorial was saved.");
                buildTable();
            })
            .catch((error) => {
                setBusy("#storeTreeTutorial", false);
                if (error.response && error.response.status === 422) {
                    paintErrors("#tutorialDetailsForm", error.response.data.errors || {});
                }
            });
    });

    /* ---- Sync tutorial ----------------------------------------------- */

    $(layout).on("click", ".syncTutorialBtn", function () {
        const id = this.getAttribute("data-id");

        axios({
            method: "post",
            url: route("plans.tree.get.theories"),
            data: { plan_id: id },
            headers: csrfHeaders(),
        }).then((response) => {
            fillSelect("sync_plan_id", response.data.htm || "");
            $('#syncTutorialForm input[name="id"]').val(id);
            modal("syncTutorialModal").show();
        });
    });

    $("#syncTutorialForm").on("submit", function (event) {
        event.preventDefault();
        clearErrors("#syncTutorialForm");
        setBusy("#syncTutorialBtn", true);

        axios({
            method: "post",
            url: route("plans.tree.sync.tutorial"),
            data: new FormData(this),
            headers: csrfHeaders(),
        })
            .then(() => {
                setBusy("#syncTutorialBtn", false);
                modal("syncTutorialModal").hide();
                showSuccess("Congratulations!", "The tutorial was synced.");
                buildTable();
            })
            .catch((error) => {
                setBusy("#syncTutorialBtn", false);
                if (error.response && error.response.status === 422) {
                    paintErrors("#syncTutorialForm", error.response.data.errors || {});
                }
            });
    });

    /* ---- Assigned students ------------------------------------------- */

    let studentsTable = null;

    $(layout).on("click", ".assignedStudents", function () {
        const planId = this.getAttribute("data-id");

        modal("viewAssignedStudentModal").show();
        studentsTable = new Tabulator("#assignedStudentModalListTable", {
            ajaxURL: route("plans.tree.assigned.list"),
            ajaxParams: { plan_id: planId },
            ajaxFiltering: true,
            pagination: "remote",
            paginationSize: 10,
            paginationSizeSelector: PAGINATION_SIZES,
            layout: "fitColumns",
            placeholder: "No students assigned",
            langs: PAGINATION_LANGS,
            columns: [
                {
                    // Photo and registration number share a cell, as they do in
                    // the existing list.
                    title: "Reg. No",
                    field: "registration_no",
                    headerHozAlign: "left",
                    widthGrow: 1,
                    minWidth: 178,
                    formatter(cell) {
                        const d = cell.getData();
                        const initials = `${(d.first_name || "")[0] || ""}${(d.last_name || "")[0] || ""}`.toUpperCase();
                        const avatar = d.photo_url
                            ? `<span class="cm-avatar"><img src="${d.photo_url}" alt=""></span>`
                            // Tone keyed off the id, so a student keeps the same
                            // colour every time the list is opened.
                            : `<span class="cm-avatar" data-cm-tone="${(Number(d.id) || 0) % 6}">${initials}</span>`;

                        return (
                            '<span class="cm-studentcell">' +
                            avatar +
                            `<a class="cm-studentlink" href="${d.url}">${cell.getValue() || ""}</a>` +
                            "</span>"
                        );
                    },
                },
                { title: "First Name", field: "first_name", headerHozAlign: "left", widthGrow: 1, minWidth: 110 },
                { title: "Last Name", field: "last_name", headerHozAlign: "left", widthGrow: 1, minWidth: 110 },
                {
                    // Untitled in the existing list too: a full-time student
                    // shows the sunset glyph, part-time the sun.
                    title: "",
                    field: "full_time",
                    headerSort: false,
                    headerHozAlign: "left",
                    width: 58,
                    formatter(cell) {
                        const full = cell.getValue() == 1;

                        return (
                            `<span class="cm-fulltime ${full ? "is-full" : ""}" title="${full ? "Full time" : "Part time"}">` +
                            (full
                                ? '<svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M12 10V2M4.93 10.93l1.41 1.41M2 18h2M20 18h2M19.07 10.93l-1.41 1.41M22 22H2M16 6l-4 4-4-4M16 18a4 4 0 0 0-8 0"></path></svg>'
                                : '<svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"></circle><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"></path></svg>') +
                            "</span>"
                        );
                    },
                },
                { title: "Semester", field: "semester", headerHozAlign: "left", widthGrow: 1, minWidth: 112 },
                {
                    // Wraps rather than ellipsising — the course name is the one
                    // value here long enough to be cut, and it is worth reading.
                    title: "Course",
                    field: "course",
                    headerHozAlign: "left",
                    widthGrow: 2,
                    minWidth: 190,
                    variableHeight: true,
                    cssClass: "cm-cell--wrap",
                },
                {
                    title: "Status",
                    field: "status_id",
                    headerHozAlign: "left",
                    widthGrow: 1,
                    minWidth: 150,
                    formatter(cell) {
                        const v = String(cell.getValue() || "");
                        if (!v) return "";

                        // Anything that reads as a problem is flagged; the rest
                        // is treated as a normal standing.
                        const bad = /suspend|withdraw|discard|defer|terminat|fail/i.test(v);

                        return `<span class="cm-statusbadge ${bad ? "is-bad" : ""}">${v}</span>`;
                    },
                },
            ],
            renderComplete() {
                refreshIcons();
                // fitColumns leaves a sub-pixel overflow that shows as a
                // horizontal scrollbar; every table in this module trims the
                // last column by 1px to absorb it.
                const cols = this.getColumns();
                if (cols.length > 0) {
                    const last = cols[cols.length - 1];
                    last.setWidth(last.getWidth() - 1);
                }
            },
        });
    });

    /* ---- Assign manager / audit user ---------------------------------- */

    /* `plan_participants.type` holds exactly these two words. They are what
     * `getAssignDetails` filters the existing assignments by and what
     * `assignParticipants` writes, and `getAssignDetails` compares the title
     * against 'Auditor' case-sensitively — so the casing is part of the
     * contract, not a label. */
    const ASSIGN_MANAGER = "Manager";
    const ASSIGN_AUDITOR = "Auditor";

    /* One searchable list of people, built the first time the modal opens. */
    let assignedUsers = null;

    function assignedUsersControl() {
        const select = document.querySelector("#assigned_user_ids");
        if (!select) return null;

        if (!assignedUsers) {
            assignedUsers = new TomSelect(select, {
                placeholder: "Search people…",
                // The modal clips its own overflow, so the list has to hang
                // off <body> to stay whole.
                dropdownParent: "body",
                dropdownClass: "ts-dropdown cm-tom-dropdown",
                plugins: ["remove_button"],
                maxOptions: 500,
            });
        }

        return assignedUsers;
    }

    function openAssign(btn, type, title) {
        const users = assignedUsersControl();

        axios({
            method: "post",
            url: route("plans.get.assign.details"),
            data: {
                yearid: btn.getAttribute("data-yearid"),
                termid: btn.getAttribute("data-attendanceSemester"),
                courseid: btn.getAttribute("data-courseid"),
                groupid: btn.getAttribute("data-groupid"),
                type,
            },
            headers: csrfHeaders(),
        })
            .then((response) => {
                clearErrors("#assignManagerOrCoOrdinatorForm");

                // The server sends the whole trail —
                // "<u>year</u> > <u>term</u> > <u>course</u> > <u>group</u> >
                // Assign <u>Manager</u>". The heading already names the role,
                // so only the trail goes in the eyebrow.
                const trail = String(response.data.title || "").split(/\s>\sAssign\s/)[0];
                $("[data-cm-assign-eyebrow]").html(trail || "Group");
                $("[data-cm-assign-title]").text(title);

                $('#assignManagerOrCoOrdinatorForm input[name="type"]').val(type);

                // `assignParticipants` explodes this on commas, so it has to
                // travel as a string — an array is a 500.
                $('#assignManagerOrCoOrdinatorForm input[name="plan_ids"]').val((response.data.plans || []).join(","));

                // Whoever is already assigned comes back as `participants`;
                // they must show as selected so a save does not drop them.
                if (users) {
                    users.clear(true);
                    (response.data.participants || []).forEach((id) => users.addItem(String(id), true));
                }

                modal("assignManagerOrCoOrdinatorModal").show();
            })
            .catch(() => {
                showSuccess("Something went wrong", "The assignment details could not be loaded.", "warn");
            });
    }

    /* Delegated from `document`, not from the tree: tw-starter's dropdown
     * `appendTo("body")`s the open menu and puts it back on close, so by the
     * time either of these is clicked it is no longer a descendant of
     * `.cm-treelayout` and a handler bound there would never fire. Nothing
     * else on this screen sits inside a dropdown, which is why the rest stay
     * delegated from the layout.
     *
     * `preventDefault` only — stopping propagation would also stop the
     * library's own body-click handler, leaving the menu open behind the
     * modal. */
    $(document).on("click", ".assignManager", function (event) {
        event.preventDefault();
        openAssign(this, ASSIGN_MANAGER, "Assign Manager");
    });

    $(document).on("click", ".assignCoOrdinator", function (event) {
        event.preventDefault();
        openAssign(this, ASSIGN_AUDITOR, "Audit User");
    });

    /* ---- Group leader: assign, deassign, history ----------------------- *
     *
     * Group leaders live in `group_leaders`, keyed by the group itself rather
     * than by each of its plans, so these flows send the tree coordinates the
     * tile already carries instead of a plan id list. A group with no plans yet
     * can still have a leader, which is why there is no plan-count guard like
     * the one on the manager flow.
     *
     * The controls sit on the Group Leader tile in the panel header, not in the
     * tree's settings menu, so every handler here is delegated from `document`
     * — the tile is server-rendered markup that is swapped wholesale after each
     * change.
     */

    let groupLeaderSelect = null;

    function groupLeaderControl() {
        const select = document.querySelector("#group_leader_ids");
        if (!select) return null;

        if (!groupLeaderSelect) {
            groupLeaderSelect = new TomSelect(select, {
                placeholder: "Search people…",
                dropdownParent: "body",
                dropdownClass: "ts-dropdown cm-tom-dropdown",
                plugins: ["remove_button"],
                maxOptions: 500,
            });
        }

        return groupLeaderSelect;
    }

    /** Prefers the server's own wording — a 403 explains which key is missing. */
    function serverMessage(error, fallback) {
        const data = error && error.response ? error.response.data : null;

        return (data && data.message) || fallback;
    }

    /** The four ids every group-leader endpoint is scoped by. */
    function leaderCoords(el) {
        return {
            yearid: el.getAttribute("data-yearid"),
            termid: el.getAttribute("data-attendanceSemester"),
            courseid: el.getAttribute("data-courseid"),
            groupid: el.getAttribute("data-groupid"),
        };
    }

    /**
     * Swaps the tile for the freshly rendered one the server sent back, so a
     * change shows without refetching the whole panel.
     */
    function paintLeaderTile(html) {
        const tile = document.querySelector("[data-cm-leader-tile]");
        if (tile && html) tile.outerHTML = html;
    }

    $(document).on("click", ".assignGroupLeader", function (event) {
        event.preventDefault();

        const users = groupLeaderControl();
        const coords = leaderCoords(this);

        axios({ method: "post", url: route("plans.get.group.leader"), data: coords, headers: csrfHeaders() })
            .then((response) => {
                clearErrors("#assignGroupLeaderForm");

                $("[data-cm-leader-eyebrow]").html(String(response.data.title || "") || "Group");

                Object.keys(coords).forEach((key) => {
                    $(`#assignGroupLeaderForm input[name="${key}"]`).val(coords[key] || "");
                });

                // Existing leaders come back selected: a save writes the
                // selection verbatim, so anything missing from it is a removal.
                if (users) {
                    users.clear(true);
                    (response.data.leaders || []).forEach((id) => users.addItem(String(id), true));
                }

                modal("assignGroupLeaderModal").show();
            })
            .catch((error) => {
                showSuccess("Something went wrong", serverMessage(error, "The group leaders could not be loaded."), "warn");
            });
    });

    $("#assignGroupLeaderForm").on("submit", function (event) {
        event.preventDefault();
        clearErrors("#assignGroupLeaderForm");

        const form = this;
        setBusy("#assignGroupLeaderBtn", true);

        axios({
            method: "post",
            url: route("plans.assign.group.leader"),
            data: {
                yearid: $('input[name="yearid"]', form).val(),
                termid: $('input[name="termid"]', form).val(),
                courseid: $('input[name="courseid"]', form).val(),
                groupid: $('input[name="groupid"]', form).val(),
                group_leader_ids: groupLeaderSelect ? groupLeaderSelect.getValue() : $("#group_leader_ids").val() || [],
            },
            headers: csrfHeaders(),
        })
            .then((response) => {
                setBusy("#assignGroupLeaderBtn", false);
                modal("assignGroupLeaderModal").hide();
                paintLeaderTile(response.data && response.data.leaders);
                showSuccess("Congratulations!", (response.data && response.data.message) || "The group leaders were saved.");
            })
            .catch((error) => {
                setBusy("#assignGroupLeaderBtn", false);

                const status = error.response ? error.response.status : 0;
                if (status === 422) {
                    const data = error.response.data || {};
                    paintErrors(
                        "#assignGroupLeaderForm",
                        data.errors || { group_leader_ids: data.message || "The group leaders could not be saved." }
                    );

                    return;
                }

                // 403 and anything else is about the request, not a field.
                modal("assignGroupLeaderModal").hide();
                showSuccess(
                    status === 403 ? "Not permitted" : "Something went wrong",
                    serverMessage(error, "The group leaders could not be saved."),
                    "warn"
                );
            });
    });

    /* Deassigning removes one person and leaves the rest alone, so it does not
     * go through the modal's replace-the-whole-set save. */
    let pendingDeassign = null;

    $(document).on("click", ".deassignGroupLeader", function (event) {
        event.preventDefault();

        const name = this.getAttribute("data-username") || "this person";
        pendingDeassign = { ...leaderCoords(this), userid: this.getAttribute("data-userid") };

        openConfirm({
            id: pendingDeassign.userid,
            action: "DEASSIGN_LEADER",
            title: "Deassign group leader?",
            message: `${name} will lose the Group Leader dashboard for this group. The change is recorded in the group's history.`,
            confirmLabel: "Deassign",
        });
    });

    $("#confirmModal .agreeWith").on("click", function () {
        if ($(this).attr("data-action") !== "DEASSIGN_LEADER" || !pendingDeassign) return;

        setBusy("#confirmModal .agreeWith", true);
        axios({
            method: "post",
            url: route("plans.deassign.group.leader"),
            data: pendingDeassign,
            headers: csrfHeaders(),
        })
            .then((response) => {
                setBusy("#confirmModal .agreeWith", false);
                hideConfirm();
                pendingDeassign = null;
                paintLeaderTile(response.data && response.data.leaders);
                showSuccess("Done", (response.data && response.data.message) || "The group leader was removed.");
            })
            .catch((error) => {
                setBusy("#confirmModal .agreeWith", false);
                hideConfirm();
                pendingDeassign = null;

                showSuccess(
                    error.response && error.response.status === 403 ? "Not permitted" : "Something went wrong",
                    serverMessage(error, "The group leader could not be removed."),
                    "warn"
                );
            });
    });

    $(document).on("click", ".groupLeaderLog", function (event) {
        event.preventDefault();

        axios({
            method: "post",
            url: route("plans.group.leader.logs"),
            data: leaderCoords(this),
            headers: csrfHeaders(),
        })
            .then((response) => {
                $("[data-cm-leaderlog-eyebrow]").text(response.data.subtitle || "Group");
                $("[data-cm-leaderlog-body]").html(response.data.htm || "");
                modal("groupLeaderLogModal").show();
            })
            .catch((error) => {
                showSuccess("Something went wrong", serverMessage(error, "The history could not be loaded."), "warn");
            });
    });

    $("#assignManagerOrCoOrdinatorForm").on("submit", function (event) {
        event.preventDefault();
        clearErrors("#assignManagerOrCoOrdinatorForm");

        const form = this;
        const planIds = String($('input[name="plan_ids"]', form).val() || "");

        // A group with no plans yet has nothing to assign anyone to. The
        // endpoint would answer 422 with a bare message and no field to hang
        // it on, so say it here instead.
        if (planIds === "") {
            paintErrors("#assignManagerOrCoOrdinatorForm", {
                assigned_user_ids: "This group has no class plans yet. Add a plan before assigning people.",
            });

            return;
        }

        setBusy("#assignParticipantsBtn", true);

        const payload = {
            type: $('input[name="type"]', form).val() || ASSIGN_MANAGER,
            plan_ids: planIds,
            assigned_user_ids: assignedUsers ? assignedUsers.getValue() : $("#assigned_user_ids").val() || [],
        };

        axios({ method: "post", url: route("plans.assign.participants"), data: payload, headers: csrfHeaders() })
            .then(() => {
                setBusy("#assignParticipantsBtn", false);
                modal("assignManagerOrCoOrdinatorModal").hide();
                showSuccess("Congratulations!", "The people were assigned.");
            })
            .catch((error) => {
                setBusy("#assignParticipantsBtn", false);
                if (error.response && error.response.status === 422) {
                    const data = error.response.data || {};
                    paintErrors(
                        "#assignManagerOrCoOrdinatorForm",
                        data.errors || { assigned_user_ids: data.message || "The people could not be assigned." }
                    );
                }
            });
    });
    /* ------------------------------------------------------------------ *
     * Send Class ICP (30 Oct 2026)
     *
     * The group's class routine PDF emailed to each of its students, with no
     * letter and no copy in their Uploads (PlanTreeClassIcpController):
     *   1. prepare: who is in the group and which PDF each gets — classmates
     *      share one; a student whose plans differ gets their own — with a
     *      preview of each and a tick box per student;
     *   2. send: one request per ticked student, each result listed as it
     *      comes back. Closing the dialog or Stop ends the run after the
     *      student in hand.
     * ------------------------------------------------------------------ */

    const icpModalEl = document.querySelector("#sendClassIcpModal");
    const icp = { coords: null, running: false, stop: false };

    const esc = (value) =>
        String(value ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[c]);
    const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`;
    const icpBody = () => icpModalEl.querySelector("[data-cm-icp-body]");
    const icpSendBtn = () => icpModalEl.querySelector("#sendClassIcpBtn");
    const icpCancelBtn = () => icpModalEl.querySelector("[data-cm-icp-cancel]");

    function icpLabels({ title, cancel }) {
        if (title) icpModalEl.querySelector("[data-cm-icp-title]").textContent = title;
        if (cancel) icpModalEl.querySelector("[data-cm-icp-cancel-label]").textContent = cancel;
    }

    /** The ticked students, in the order they are listed. */
    function icpPicked() {
        return Array.from(icpModalEl.querySelectorAll("[data-cm-icp-student]:checked")).map((box) => ({
            id: box.value,
            registration_no: box.getAttribute("data-reg"),
            name: box.getAttribute("data-name"),
        }));
    }

    /** Keeps the Send button, each set's tick box and its "n of m" in step with the ticks. */
    function icpSync() {
        const picked = icpPicked().length;
        const btn = icpSendBtn();
        btn.hidden = icp.running || !icpModalEl.querySelector("[data-cm-icp-student]");
        btn.disabled = picked === 0;
        icpModalEl.querySelector("[data-cm-icp-send-label]").textContent = picked
            ? `Send to ${plural(picked, "student", "students")}`
            : "Select students to send to";

        icpModalEl.querySelectorAll("[data-cm-icp-set]").forEach((set) => {
            const boxes = set.querySelectorAll("[data-cm-icp-student]");
            const ticked = set.querySelectorAll("[data-cm-icp-student]:checked").length;
            const all = set.querySelector("[data-cm-icp-all]");
            if (all) {
                all.checked = ticked === boxes.length;
                all.indeterminate = ticked > 0 && ticked < boxes.length;
            }
            const counter = set.querySelector("[data-cm-icp-picked]");
            if (counter) counter.textContent = `${ticked} of ${boxes.length} selected`;
        });
    }

    function icpSummary(data) {
        const sets = data.groups || [];
        const skipped = data.skipped || [];
        const sending = sets.reduce((sum, set) => sum + set.students.length, 0);

        const setHtml = sets
            .map(
                (set, i) => `<li class="cm-icp__set" data-cm-icp-set="${i}">
                    <div class="cm-icp__row">
                        <input type="checkbox" class="cm-icp__box" data-cm-icp-all="${i}" checked aria-label="Select every student in this set">
                        <div class="cm-icp__name">
                            <strong>${esc(set.name)}</strong>
                            <span>${esc(set.course)} · ${esc(set.term)} · ${plural(set.weeks, "week", "weeks")}</span>
                        </div>
                        <span class="cm-icp__count">${plural(set.count, "student", "students")}</span>
                        <a class="cm-icp__preview" href="${esc(set.preview_url)}" target="_blank" rel="noopener">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><path d="M14 2v6h6"></path></svg>
                            Preview PDF
                        </a>
                    </div>
                    ${
                        set.variant
                            ? `<p class="cm-icp__variant">These students' class plans are not the same as the rest of the group's (a resit or an extra module, for example), so they get a PDF of their own.</p>`
                            : ""
                    }
                    ${set.warnings && set.warnings.length ? `<ul class="cm-icp__warn">${set.warnings.map((w) => `<li>${esc(w)}</li>`).join("")}</ul>` : ""}
                    <details class="cm-icp__people"${sets.length > 1 || set.count <= 12 ? " open" : ""}>
                        <summary>Students · <span data-cm-icp-picked>${set.count} of ${set.count} selected</span></summary>
                        <ul>${set.students
                            .map(
                                (st) => `<li><label>
                                    <input type="checkbox" class="cm-icp__box" data-cm-icp-student value="${esc(st.id)}" data-reg="${esc(st.registration_no)}" data-name="${esc(st.name)}" checked>
                                    <b>${esc(st.registration_no)}</b><span>${esc(st.name)}</span>
                                </label></li>`
                            )
                            .join("")}</ul>
                    </details>
                </li>`
            )
            .join("");

        const skippedHtml = skipped.length
            ? `<div class="cm-icp__skipped"><strong>${plural(skipped.length, "student is", "students are")} left out</strong><ul>${skipped
                  .map((st) => `<li><b>${esc(st.registration_no)}</b> ${esc(st.name)} — ${esc(st.reason)}</li>`)
                  .join("")}</ul></div>`
            : "";

        icpBody().innerHTML = `
            <p class="cm-icp__lead">${
                sending
                    ? `${plural(data.total, "student is", "students are")} assigned to this group's class plans. Everyone with the same class plans gets the same PDF, emailed to their institutional and personal addresses. No letter is made and nothing is added to their documents. Open the PDF to check it before you send.`
                    : "None of this group's students can be sent a class routine."
            }</p>
            ${data.redirect_to ? `<div class="cm-icp__note">This is a test install: every email goes to <b>${esc(data.redirect_to)}</b>, not to the students.</div>` : ""}
            ${sets.length ? `<ul class="cm-icp__sets">${setHtml}</ul>` : ""}
            ${skippedHtml}`;
        icpSync();
    }

    function icpMessage(text) {
        icpBody().innerHTML = `<div class="cm-icp__empty">${esc(text)}</div>`;
        icpSendBtn().hidden = true;
    }

    $(document).on("click", ".sendClassIcp", function (event) {
        event.preventDefault();
        if (!icpModalEl || icp.running) return;

        icp.coords = leaderCoords(this);
        icpModalEl.querySelector("[data-cm-icp-eyebrow]").textContent = "Group";
        icpLabels({ title: "Send Class ICP", cancel: "Cancel" });
        icpBody().innerHTML = '<div class="cm-icp__loading"><span class="cm-icp__spin"></span>Finding the group\'s students and their class routines…</div>';
        icpSendBtn().hidden = true;
        modal("sendClassIcpModal").show();

        axios({ method: "post", url: route("plans.tree.class.icp.prepare"), data: icp.coords, headers: csrfHeaders() })
            .then((response) => {
                if (response.data.title) icpModalEl.querySelector("[data-cm-icp-eyebrow]").textContent = response.data.title;
                icpSummary(response.data || {});
            })
            .catch((error) => {
                const data = error.response ? error.response.data || {} : {};
                if (data.title) icpModalEl.querySelector("[data-cm-icp-eyebrow]").textContent = data.title;
                icpMessage(serverMessage(error, "The group's students could not be loaded. Please try again."));
            });
    });

    /* Download the ICP (7 Dec 2026): the same group PDF Send Class ICP attaches, saved
     * straight away. The menu is portalled to <body>, so the busy state goes on every
     * Class ICP button (only one group panel is open at a time). A failure opens the
     * ICP dialog with the server's reason. */
    let icpDownloading = false;
    const icpBusy = (on) => document.querySelectorAll(".cm-icpdrop").forEach((el) => {
        el.classList.toggle("is-busy", on);
        el.querySelector(".dropdown-toggle")?.setAttribute("aria-busy", on ? "true" : "false");
    });

    $(document).on("click", ".downloadClassIcp", function (event) {
        event.preventDefault();
        if (icpDownloading) return;
        icpDownloading = true;
        icpBusy(true);

        axios({ method: "get", url: route("plans.tree.class.icp.download"), params: leaderCoords(this), responseType: "blob" })
            .then((response) => {
                const header = response.headers["content-disposition"] || "";
                const match = header.match(/filename="?([^";]+)"?/i);
                const url = URL.createObjectURL(response.data);
                const link = document.createElement("a");
                link.href = url;
                link.download = match ? match[1] : "Class_Routine.pdf";
                document.body.appendChild(link);
                link.click();
                link.remove();
                setTimeout(() => URL.revokeObjectURL(url), 10000);
            })
            .catch(async (error) => {
                let message = "The class routine could not be downloaded. Please try again.";
                const data = error.response && error.response.data;
                if (data && typeof data.text === "function") {
                    try { message = JSON.parse(await data.text()).message || message; } catch (e) { /* not JSON: keep the fallback */ }
                }
                if (!icpModalEl || icp.running) return;
                icpModalEl.querySelector("[data-cm-icp-eyebrow]").textContent = "Group";
                icpLabels({ title: "Download the ICP", cancel: "Close" });
                icpMessage(message);
                modal("sendClassIcpModal").show();
            })
            .finally(() => {
                icpDownloading = false;
                icpBusy(false);
            });
    });

    if (icpModalEl) {
        icpModalEl.addEventListener("change", (event) => {
            const all = event.target.closest("[data-cm-icp-all]");
            if (all) {
                const set = all.closest("[data-cm-icp-set]");
                set.querySelectorAll("[data-cm-icp-student]").forEach((box) => (box.checked = all.checked));
            }
            if (event.target.matches("[data-cm-icp-all], [data-cm-icp-student]")) icpSync();
        });

        // Stop (during a run) ends it after the student in hand and keeps the results on screen.
        icpCancelBtn().addEventListener("click", () => {
            if (!icp.running) return;
            icp.stop = true;
            icpLabels({ cancel: "Stopping…" });
        });

        // Native listener: the theme's event type has dots in it (see wireConfirmReset).
        icpModalEl.addEventListener("hidden.tw.modal", () => {
            if (icp.running) icp.stop = true;
        });

        icpSendBtn().addEventListener("click", () => icpRun());
    }

    async function icpRun() {
        const queue = icpPicked();
        if (!queue.length || icp.running) return;

        icp.running = true;
        icp.stop = false;
        icpSendBtn().hidden = true;
        icpCancelBtn().removeAttribute("data-tw-dismiss"); // Stop, not close
        icpLabels({ title: "Sending Class ICP", cancel: "Stop" });
        icpBody().innerHTML = `<div class="cm-icp__run">
                <div class="cm-icp__progress"><span data-cm-icp-progress></span><span class="cm-icp__meter"><span data-cm-icp-meter style="width:0%"></span></span></div>
                <ul class="cm-icp__results" data-cm-icp-results></ul>
            </div>`;
        const progress = icpBody().querySelector("[data-cm-icp-progress]");
        const meter = icpBody().querySelector("[data-cm-icp-meter]");
        const list = icpBody().querySelector("[data-cm-icp-results]");

        let sent = 0;
        let failed = 0;
        let halted = "";

        for (let i = 0; i < queue.length; i++) {
            if (icp.stop) break;
            const student = queue[i];
            progress.textContent = `Sending ${i + 1} of ${queue.length} · ${student.registration_no}`;
            meter.style.width = `${Math.round((i / queue.length) * 100)}%`;

            let ok = false;
            let text = "";
            try {
                const response = await axios({
                    method: "post",
                    url: route("plans.tree.class.icp.send"),
                    data: { ...icp.coords, student_id: student.id },
                    headers: csrfHeaders(),
                });
                ok = true;
                const to = response.data && response.data.emailed_to;
                text = to && to.length ? `Emailed to ${to.join(", ")}` : (response.data && response.data.message) || "Sent.";
            } catch (error) {
                const status = error.response ? error.response.status : 0;
                text = serverMessage(error, status ? "The routine could not be sent." : "No answer from the server.");
                // a lapsed session fails every request after it: stop rather than fail the rest one by one
                if (status === 401 || status === 419) {
                    halted = "Your session has expired. Reload the page, sign in and send to the students not sent yet.";
                }
            }

            ok ? sent++ : failed++;
            list.insertAdjacentHTML(
                "beforeend",
                `<li class="cm-icp__result ${ok ? "is-ok" : "is-bad"}"><span class="cm-icp__mark">${ok ? "✓" : "!"}</span><span><b>${esc(
                    student.registration_no
                )}</b> ${esc(student.name)}<em>${esc(text)}</em></span></li>`
            );
            list.lastElementChild.scrollIntoView({ block: "nearest" });
            if (halted) break;
        }

        const notSent = queue.length - sent - failed;
        meter.style.width = "100%";
        progress.textContent =
            `${plural(sent, "student", "students")} sent` +
            (failed ? ` · ${failed} failed` : "") +
            (notSent ? ` · ${notSent} not sent (stopped)` : "");
        if (halted) list.insertAdjacentHTML("beforeend", `<li class="cm-icp__result is-bad"><span class="cm-icp__mark">!</span><span>${esc(halted)}</span></li>`);

        icp.running = false;
        icpCancelBtn().setAttribute("data-tw-dismiss", "modal");
        icpLabels({ title: sent ? "Class ICP sent" : "No Class ICP sent", cancel: "Close" });

        // closed part-way: say how far it got
        if (!icpModalEl.classList.contains("show")) {
            showSuccess(sent ? "Class ICP sent" : "No Class ICP sent", esc(progress.textContent), failed || notSent ? "warn" : "ok");
        }
    }
})();
