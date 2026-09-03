(function (root, factory) {
    if (typeof exports === 'object' && typeof module !== 'undefined') {
        // CommonJS / Node / esbuild environment
        factory(exports);
    } else {
        // Loading from browser
        factory(root);
    }
}(typeof self !== 'undefined' ? self : this, function (exports) {

    function initGrid(grid) {
        $('th.header-ordered', grid).on('click', tableOrderedHeaderClick);
        $('.submit', grid).on('click', function () {
            $(this).closest('form').submit();
        });

        // Cancel search button clears all filter input
        $('a.search-cancel', grid).on('click', function () {
            const $filterRow = $(this).closest('tr');
            $('input', $filterRow).val('');
            $('select', $filterRow).val('');
            $filterRow.closest('form').submit();
        });

        // Auto-submit on filter input
        $('tr.search input', grid).on('keyup', function (e) {
            e.preventDefault();
            if (e.keyCode === 13) $(this).closest('form').submit();
        });

        // Auto-submit on filter selection change
        $('tr.search select', grid).on('change', function () {
            $(this).closest('form').submit();
        });

        // Create pagination buttons
        const $pagination = $('ul.pagination', grid);
        $pagination.each(function () {
            const $pagination = $(this);
            const $grid = $pagination.closest('form');
            const currentPage = parseInt($('input[name="page"]', $grid).val());
            let dx;
            const distance = (dx = $pagination.data('distance')) === undefined ? 4 : dx;
            const totalPages = $pagination.data('total-pages');
            const addButton = function (pageNum, caption) {
                if(caption===undefined) caption = pageNum;
                const $li = $("<li><a href='?page="+pageNum+"' class='paginate' data-page='" + pageNum + "'>" + caption + "</a></li>");
                if (pageNum === currentPage) $li.addClass('active');
                $pagination.append($li);
            }
            // The [1] button if not displayed with the group
            if (currentPage > distance + 1) {
                addButton(1);
            }
            // The [...] button between the [1] and the first grouped page button
            if (currentPage > distance + 2) {
                // TODO: if [...] represents exactly a single number, it should be displayed as a button
                addButton(Math.floor((1 + currentPage - distance) / 2), '...');
            }
            // Grouped numbered buttons from [currentPage - distance] to [currentPage + distance]
            for (let i = currentPage - distance; i <= currentPage + distance; i++) {
                if (i > 0 && i <= totalPages) {
                    addButton(i);
                }
            }
            // The [...] button between the last grouped page button and the [Last] button
            if (currentPage < totalPages - distance - 1) {
                addButton(Math.floor((totalPages + currentPage + distance) / 2), '...');
            }
            // The [Last] button if isn't displayed within the group
            if (currentPage < totalPages - distance) {
                addButton(totalPages);
            }
        });
        $('ul.pagination li a.paginate', grid).on('click', function (e) {
            e.preventDefault();
            const $pagination = $(this).closest('ul.pagination');
            const $grid = $pagination.closest('form');
            const pageNum = $(this).data('page');
            if($(this).parent().hasClass('disabled') || $(this).hasClass('disabled')) return false;
            $('input[name="page"]', $grid).val(pageNum);
            $grid.submit();
            return false;
        });

        const $forms = grid === undefined ? $('form.ujax') : $(grid);
        $forms.on('submit', function (e) {
            e.preventDefault();
            const $form = $(this);
            let gridId = $form.attr('id');
            const url = $form.attr('action') || window.location.href.split('?')[0];
            const formData = $form.serialize();
            // console.log('Grid form data:', formData); // TODO: remove

            $.ajax({
                type: 'GET',
                url: url,
                data: formData,
                success: function (response) {
                    const $response = $(response);
                    const $newForm = $(gridId === undefined ? 'form.ujax' : 'form#' + gridId, $response);
                    $form.replaceWith($newForm);
                    const $replacedForm = $(gridId === undefined ? 'form.ujax' : 'form#' + gridId);
                    initGrid($replacedForm);
                },
                error: function (xhr, status, error) {
                    console.error('Form submission failed:', error);
                }
            });
        });
    }

    /**
     * Click on the sortable header cell. Switches order in cycle: null -> ASC -> DESC -> null
     *
     * All columns have a sorting order ('ASC'/'DESC' or ''=none) and a sorting priority (integer).
     * With different priorities, we can sort the table by multiple columns.
     *
     * The default click on a sorted column reverses the sorting order. (And makes the column the first priority if was not)
     * The default click on a non-sorted column deletes previous sorting and makes the column the 1-priority
     *
     * Ctrl-click on a non-sorted column adds a secondary order.
     * Ctrl-click on a sorted column reverses the secondary order.
     */
    function tableOrderedHeaderClick(ev) {
        const $row = $(this).closest('tr');
        const $inpOrd = $('input', this);
        // The actual sorting direction of the clicked column ('ASC'/'DESC'/'')
        const actOrd = $inpOrd.val() !== '' ? $inpOrd.val().split(';')[0] : '';
        // The actual sorting priority of the clicked column (1,...)
        const actPrio = $inpOrd.val() !== '' ? $inpOrd.val().split(';')[1] : '';

        if (ev.ctrlKey) {
            const ord = actOrd === '' ? 'ASC' : (actOrd === 'ASC' ? 'DESC' : '');
            let prio = actPrio;
            if (ord) {
                // Finds the max priority number, except itself
                let max = 0;
                $('input', $row).each(function () {
                    if ($(this).val().split(';')[1] === prio) return;
                    const a = $(this).val() !== '' ? parseInt($(this).val().split(';')[1]) : 0;
                    if (a > max) max = a;
                });
                prio = max + 1;
            } else {
                // Decreases all higher priority number
                prio = '';
                $('input', $row).each(function () {
                    const vv = $(this).val() ? $(this).val().split(';') : ['', ''];
                    if (vv[0] !== '' && vv[1] !== '' && parseInt(vv[1]) > parseInt(actPrio)) $(this).val('' + vv[0] + ';' + (parseInt(vv[1]) - 1));
                });
            }
            $inpOrd.val(ord ? ord + ';' + parseInt(prio) : '');
            $inpOrd.attr('disabled', !ord);
        } else {
            // Delete all orders
            $('input', $row).each(function () {
                $(this).val('');
                $(this).attr('disabled', true);
            });
            // Reverse the current order
            const ord = actOrd === 'ASC' ? 'DESC' : 'ASC';
            const prio = 1;
            $inpOrd.val(ord + ';' + prio);
            $inpOrd.attr('disabled', false);
            console.log('Ordering table by', $inpOrd.attr('name'), prio);
        }
        $(this).closest('form').submit();
    }

    exports.initGrid = initGrid;
    exports.tableOrderedHeaderClick = tableOrderedHeaderClick;
}));
