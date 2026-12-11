(function () {
    var search = document.getElementById('menu-search');
    var emptyState = document.getElementById('menu-empty');
    var searchResults = document.getElementById('menu-search-results');
    var items = Array.prototype.slice.call(document.querySelectorAll('[data-menu-item]'));
    var toggle = document.querySelector('.sidebar-toggle');
    var backdrop = document.querySelector('.sidebar-backdrop');
    var sidebar = document.getElementById('app-sidebar');
    var menu = document.getElementById('menu-results');
    var pendingFilterFocus = null;
    var activeSearchableSelectPosition = null;

    document.addEventListener('scroll', function () {
        if (activeSearchableSelectPosition) activeSearchableSelectPosition();
    }, true);
    window.addEventListener('resize', function () {
        if (activeSearchableSelectPosition) activeSearchableSelectPosition();
    });

    var loginLoading = document.querySelector('[data-login-loading]');
    function showLoginLoading() {
        var loginWrap = document.querySelector('.login-wrap');
        if (loginWrap) loginWrap.classList.add('is-authenticating');
        if (loginLoading) loginLoading.setAttribute('aria-hidden', 'false');
    }
    document.querySelectorAll('[data-google-signin]').forEach(function (button) {
        button.addEventListener('click', showLoginLoading);
    });

    function normalize(value) {
        return value.toLocaleLowerCase()
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .replace(/[^a-z0-9]+/g, ' ')
            .trim();
    }

    function editDistanceAtMostOne(left, right) {
        if (Math.abs(left.length - right.length) > 1) {
            return false;
        }

        var leftIndex = 0;
        var rightIndex = 0;
        var edits = 0;
        while (leftIndex < left.length && rightIndex < right.length) {
            if (left[leftIndex] === right[rightIndex]) {
                leftIndex += 1;
                rightIndex += 1;
                continue;
            }
            edits += 1;
            if (edits > 1) {
                return false;
            }
            if (left.length > right.length) {
                leftIndex += 1;
            } else if (right.length > left.length) {
                rightIndex += 1;
            } else {
                leftIndex += 1;
                rightIndex += 1;
            }
        }
        if (leftIndex < left.length || rightIndex < right.length) {
            edits += 1;
        }
        return edits <= 1;
    }

    var pageIndex = items.map(function (item, index) {
        var title = normalize(item.dataset.pageTitle || item.textContent);
        var terms = normalize(item.dataset.searchTerms || '');
        var searchWords = (title + ' ' + terms).split(' ').filter(Boolean);

        return {
            href: item.href,
            title: title,
            searchWords: searchWords,
            section: item.dataset.foundIn || 'Pages',
            pageTitle: item.dataset.pageTitle || item.textContent.trim(),
            pageKey: title,
            searchKey: '',
            targetText: '',
            kind: 'page',
            originalIndex: index
        };
    });
    var pageIndexReady = false;
    var pageIndexPromise = null;
    var searchSequence = 0;

    function addPageTargets(pageLink, html, offset) {
        var parsed = new DOMParser().parseFromString(html, 'text/html');
        var container = parsed.querySelector('.main-content .container');
        if (!container) {
            return;
        }
        var pageTitle = (parsed.querySelector('.main-content') || {}).dataset;
        pageTitle = pageTitle && pageTitle.pageTitle || (parsed.querySelector('h1') || {}).textContent || pageLink.dataset.pageTitle;
        var selectors = 'h1, h2, h3, label, legend, button:not([type=hidden]), .panel-head, th';
        Array.prototype.forEach.call(container.querySelectorAll(selectors), function (element, elementIndex) {
            if (element.closest('[hidden], .sr-only') || element.getAttribute('aria-hidden') === 'true') {
                return;
            }
            var text = (element.innerText || element.textContent || '').replace(/\s+/g, ' ').trim();
            if (!text || normalize(text).length < 2) {
                return;
            }
            var context = '';
            var panel = element.closest('.panel');
            if (panel && !element.classList.contains('panel-head')) {
                var heading = panel.querySelector('.panel-head h2, .panel-head h3');
                if (heading && heading !== element) {
                    context = heading.textContent.trim();
                }
            }
            var labelControl = element.tagName === 'LABEL' ? element.querySelector('input, select, textarea') : null;
            var controlTerms = labelControl ? [labelControl.name, labelControl.placeholder, labelControl.getAttribute('aria-label')].filter(Boolean).join(' ') : '';
            var targetText = element.tagName === 'LABEL' ? text : text;
            var searchable = normalize([pageTitle, context, text, controlTerms].join(' '));
            if (!searchable) {
                return;
            }
            var sourceUrl = new URL(pageLink.href, window.location.href);
            var pageKey = normalize([pageTitle, sourceUrl.searchParams.get('page') || 'dashboard', sourceUrl.searchParams.get('id') || ''].join(' '));
            var searchKey = normalize([context, text, controlTerms].join(' '));
            if (pageIndex.some(function (entry) { return entry.pageKey === pageKey && entry.searchKey === searchKey; })) {
                return;
            }
            pageIndex.push({
                href: pageLink.href.split('#')[0] + '#search=' + encodeURIComponent(targetText),
                title: normalize(text),
                searchWords: searchable.split(' ').filter(Boolean),
                section: pageTitle + (context ? ' · ' + context : ''),
                pageTitle: pageTitle,
                pageKey: pageKey,
                searchKey: searchKey,
                targetText: targetText,
                kind: element.tagName.toLowerCase(),
                originalIndex: offset + elementIndex + 1
            });
        });
    }

    function buildPageIndex() {
        if (pageIndexPromise) {
            return pageIndexPromise;
        }
        if (main && !main.dataset.searchIndexCollected) {
            addPageTargets({ href: window.location.href, dataset: { pageTitle: main.dataset.pageTitle || document.title } }, main.outerHTML, 10000000);
            main.dataset.searchIndexCollected = 'true';
        }
        pageIndexPromise = Promise.all(items.map(function (item, index) {
            return fetch(item.href, {
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' }
            }).then(function (response) {
                if (!response.ok) {
                    return '';
                }
                return response.text().then(function (html) {
                    addPageTargets(item, html, (index + 1) * 10000);
                    return '';
                });
            }).catch(function () { return ''; });
        })).then(function () {
            pageIndexReady = true;
            return pageIndex;
        });
        return pageIndexPromise;
    }

    function matchScore(entry, query) {
        if (query === entry.title) {
            return 120;
        }
        if (entry.title.indexOf(query) === 0) {
            return 105;
        }
        if (entry.title.indexOf(query) !== -1) {
            return 90;
        }

        var queryWords = query.split(' ').filter(Boolean);
        var scores = queryWords.map(function (queryWord) {
            if (entry.searchWords.indexOf(queryWord) !== -1) {
                return 12;
            }
            if (entry.searchWords.some(function (word) { return word.indexOf(queryWord) === 0; })) {
                return 8;
            }
            if (queryWord.length >= 4 && entry.searchWords.some(function (word) {
                return editDistanceAtMostOne(queryWord, word);
            })) {
                return 4;
            }
            return 0;
        });

        if (scores.some(function (score) { return score === 0; })) {
            return 0;
        }
        return 40 + scores.reduce(function (total, score) { return total + score; }, 0);
    }

    function displayResults(query) {
        var results = pageIndex.map(function (entry) {
            return { entry: entry, score: query ? matchScore(entry, query) : 1 };
        }).filter(function (result) {
            return result.score > 0;
        }).sort(function (left, right) {
            return right.score - left.score || left.entry.originalIndex - right.entry.originalIndex;
        }).slice(0, 12);
        if (!searchResults) {
            return results;
        }
        if (menu) {
            menu.hidden = !!query;
        }
        searchResults.replaceChildren();
        results.forEach(function (result, index) {
            var link = document.createElement('a');
            link.className = 'menu-search-result';
            link.href = result.entry.href;
            link.setAttribute('role', 'option');
            link.dataset.searchResult = 'true';
            link.dataset.resultIndex = String(index);
            var title = document.createElement('strong');
            title.textContent = result.entry.targetText || result.entry.pageTitle;
            var context = document.createElement('small');
            context.textContent = result.entry.targetText ? 'Found in · ' + result.entry.section : result.entry.section + ' page';
            link.appendChild(title);
            link.appendChild(context);
            searchResults.appendChild(link);
        });
        searchResults.hidden = !query || results.length === 0;
        search.setAttribute('aria-expanded', query && results.length ? 'true' : 'false');
        emptyState.hidden = !query || results.length > 0 || !pageIndexReady;
        return results;
    }

    function isMobile() {
        return window.matchMedia('(max-width: 820px)').matches;
    }

    if (sidebar) {
        sidebar.setAttribute('aria-hidden', isMobile() ? 'true' : 'false');
    }

    if (search) {
        search.addEventListener('input', function () {
            var query = normalize(search.value);
            var sequence = ++searchSequence;
            displayResults(query);
            if (query && !pageIndexReady) {
                emptyState.hidden = false;
                emptyState.textContent = 'Searching page headings and labels…';
                buildPageIndex().then(function () {
                    if (sequence === searchSequence) {
                        emptyState.textContent = 'No matching pages or labels. Try another term.';
                        displayResults(normalize(search.value));
                    }
                });
            }
        });

        search.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                var results = displayResults(normalize(search.value));
                if (results.length) {
                    window.location.href = results[0].entry.href;
                }
            } else if (event.key === 'ArrowDown') {
                var firstResult = searchResults && searchResults.querySelector('.menu-search-result');
                if (firstResult) {
                    event.preventDefault();
                    firstResult.focus();
                }
            } else if (event.key === 'Escape' && search.value) {
                search.value = '';
                displayResults('');
            }
        });
    }

    function setMenuOpen(open) {
        var mobile = isMobile();
        document.body.classList.toggle('sidebar-open', mobile && open);
        if (sidebar) {
            sidebar.setAttribute('aria-hidden', mobile && !open ? 'true' : 'false');
        }
        if (toggle) {
            toggle.setAttribute('aria-expanded', mobile && open ? 'true' : 'false');
            toggle.setAttribute('aria-label', mobile && open ? 'Close menu' : 'Open menu');
        }
    }

    function focusSearchTarget() {
        var hash = window.location.hash;
        if (!hash || hash.indexOf('#search=') !== 0 || !main) {
            return;
        }
        var targetText;
        try {
            targetText = decodeURIComponent(hash.slice(8));
        } catch (error) {
            return;
        }
        var wanted = normalize(targetText);
        var candidates = Array.prototype.slice.call(main.querySelectorAll('h1, h2, h3, label, legend, button:not([type=hidden]), .panel-head, th'));
        var target = candidates.find(function (element) {
            return normalize(element.innerText || element.textContent || '') === wanted;
        }) || candidates.find(function (element) {
            var value = normalize(element.innerText || element.textContent || '');
            return value.indexOf(wanted) !== -1;
        });
        if (!target) {
            return;
        }
        target.scrollIntoView({ behavior: 'smooth', block: 'center' });
        var control = target.tagName === 'LABEL' ? target.querySelector('input, select, textarea') : null;
        var focusTarget = control || target;
        if (!control && !focusTarget.hasAttribute('tabindex')) {
            focusTarget.setAttribute('tabindex', '-1');
            focusTarget.addEventListener('blur', function () { focusTarget.removeAttribute('tabindex'); }, { once: true });
        }
        focusTarget.focus({ preventScroll: true });
        target.classList.add('search-target-highlight');
        window.setTimeout(function () { target.classList.remove('search-target-highlight'); }, 2200);
    }

    focusSearchTarget();

    if (toggle) {
        toggle.addEventListener('click', function () {
            setMenuOpen(!document.body.classList.contains('sidebar-open'));
        });
    }

    if (backdrop) {
        backdrop.addEventListener('click', function () {
            setMenuOpen(false);
        });
    }

    items.forEach(function (item) {
        item.addEventListener('click', function () {
            setMenuOpen(false);
        });
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            setMenuOpen(false);
        }
    });

    window.addEventListener('resize', function () {
        setMenuOpen(false);
    });

    var main = document.querySelector('.main-content');
    var preloader = document.getElementById('app-preloader');
    var activeRequest = null;
    var queryEncodingSequence = 0;
    var toastContainer = null;
    var searchableSelectCount = 0;
    var loadingTimer = null;
    var loadingStartedAt = 0;
    var loadingGeneration = 0;

    function getToastContainer() {
        if (!toastContainer) {
            toastContainer = document.getElementById('toast-container');
            if (!toastContainer) {
                toastContainer = document.createElement('div');
                toastContainer.id = 'toast-container';
                toastContainer.className = 'toast-container';
                toastContainer.setAttribute('aria-live', 'polite');
                toastContainer.setAttribute('aria-relevant', 'additions');
                document.body.appendChild(toastContainer);
            }
        }
        return toastContainer;
    }

    function showToast(message, type) {
        if (!message) {
            return;
        }
        var icons = { success: '✓', error: '!', warning: '!', info: 'i' };
        var toast = document.createElement('div');
        toast.className = 'toast-item toast-' + type;
        toast.setAttribute('role', type === 'error' ? 'alert' : 'status');

        var icon = document.createElement('span');
        icon.className = 'toast-icon';
        icon.setAttribute('aria-hidden', 'true');
        icon.textContent = icons[type] || icons.info;

        var text = document.createElement('span');
        text.className = 'toast-message';
        text.textContent = message;

        var close = document.createElement('button');
        close.type = 'button';
        close.className = 'toast-close';
        close.setAttribute('aria-label', 'Dismiss notification');
        close.textContent = '×';

        var progress = document.createElement('span');
        progress.className = 'toast-progress';
        progress.setAttribute('aria-hidden', 'true');

        toast.appendChild(icon);
        toast.appendChild(text);
        toast.appendChild(close);
        toast.appendChild(progress);
        getToastContainer().appendChild(toast);

        var timeout = window.setTimeout(dismiss, 5500);
        close.addEventListener('click', dismiss);
        window.setTimeout(function () { toast.classList.add('is-visible'); }, 20);

        function dismiss() {
            window.clearTimeout(timeout);
            toast.classList.remove('is-visible');
            window.setTimeout(function () { toast.remove(); }, 240);
        }
    }

    window.toastr = {
        success: function (message) { showToast(message, 'success'); },
        error: function (message) { showToast(message, 'error'); },
        warning: function (message) { showToast(message, 'warning'); },
        info: function (message) { showToast(message, 'info'); }
    };

    function showPageToasts(source) {
        if (!source) {
            return;
        }
        var success = source.getAttribute('data-toast-success') || '';
        var error = source.getAttribute('data-toast-error') || '';
        source.setAttribute('data-toast-success', '');
        source.setAttribute('data-toast-error', '');
        if (success) {
            window.toastr.success(success);
        }
        if (error) {
            window.toastr.error(error);
        }
    }

    function initializeSearchableSelects(root) {
        if (!root) {
            return;
        }
        Array.prototype.forEach.call(document.querySelectorAll('.searchable-select-menu[data-searchable-portal="true"]'), function (orphanedMenu) {
            if (orphanedMenu._searchableOwner && !orphanedMenu._searchableOwner.isConnected) {
                orphanedMenu.remove();
                activeSearchableSelectPosition = null;
            }
        });
        Array.prototype.forEach.call(root.querySelectorAll('select:not([multiple]):not([data-native-select])'), function (select) {
            if (select.dataset.searchableInitialized === 'true') {
                return;
            }

            searchableSelectCount += 1;
            var wrapper = document.createElement('div');
            var input = document.createElement('input');
            var toggle = document.createElement('button');
            var menu = document.createElement('div');
            var listId = 'searchable-select-options-' + searchableSelectCount;
            var selected = select.options[select.selectedIndex];
            var emptyOptionLabel = selected && !selected.value ? selected.textContent.trim() : '';
            var label = select.getAttribute('aria-label');
            var isOpen = false;
            var activeIndex = -1;
            var visibleOptions = [];

            wrapper.className = 'searchable-select';
            input.type = 'text';
            input.autocomplete = 'off';
            input.className = 'searchable-select-input';
            input.setAttribute('role', 'combobox');
            input.setAttribute('aria-expanded', 'false');
            input.setAttribute('aria-controls', listId);
            input.setAttribute('aria-autocomplete', 'list');
            if (label) {
                input.setAttribute('aria-label', label);
            }
            if (select.getAttribute('aria-labelledby')) input.setAttribute('aria-labelledby', select.getAttribute('aria-labelledby'));
            input.placeholder = select.dataset.searchPlaceholder || emptyOptionLabel || 'Type to search';
            input.required = select.required;
            input.disabled = select.disabled;
            input.value = selected && selected.value ? selected.textContent.trim() : '';
            if (select.id) {
                input.id = select.id;
                select.removeAttribute('id');
            }

            toggle.type = 'button';
            toggle.className = 'searchable-select-toggle';
            toggle.setAttribute('aria-label', label ? 'Show options for ' + label : 'Show options');
            toggle.setAttribute('aria-controls', listId);
            toggle.setAttribute('aria-expanded', 'false');
            toggle.innerHTML = '<svg viewBox="0 0 20 20" aria-hidden="true"><path d="m5.5 7.5 4.5 4.5 4.5-4.5"/></svg>';

            menu.id = listId;
            menu.className = 'searchable-select-menu';
            menu.dataset.searchablePortal = 'true';
            menu._searchableOwner = wrapper;
            if (typeof menu.showPopover === 'function') menu.setAttribute('popover', 'manual');
            menu.setAttribute('role', 'listbox');
            menu.hidden = true;

            select.dataset.searchableInitialized = 'true';
            select.hidden = true;
            select.setAttribute('aria-hidden', 'true');
            select.tabIndex = -1;
            select.required = false;
            select.parentNode.insertBefore(wrapper, select);
            wrapper.appendChild(input);
            wrapper.appendChild(toggle);
            var owningDialog = select.closest('dialog');
            (owningDialog || document.body).appendChild(menu);
            wrapper.appendChild(select);

            function positionMenu() {
                if (menu.hidden || !input.isConnected) return;
                var bounds = input.getBoundingClientRect();
                var gap = 6;
                var below = Math.max(0, window.innerHeight - bounds.bottom - gap - 8);
                var above = Math.max(0, bounds.top - gap - 8);
                var openAbove = below < 150 && above > below;
                var available = openAbove ? above : below;
                menu.style.position = 'fixed';
                menu.style.left = Math.max(8, Math.min(bounds.left, window.innerWidth - bounds.width - 8)) + 'px';
                menu.style.width = Math.min(bounds.width, window.innerWidth - 16) + 'px';
                menu.style.maxHeight = Math.max(90, Math.min(280, available)) + 'px';
                menu.style.top = openAbove ? 'auto' : (bounds.bottom + gap) + 'px';
                menu.style.bottom = openAbove ? (window.innerHeight - bounds.top + gap) + 'px' : 'auto';
            }

            function setValidity() {
                var value = input.value.trim();
                var validSelection = !!select.value || (!input.required && value === '');
                input.setCustomValidity(validSelection || value === '' ? '' : 'Choose a value from the options.');
                if (validSelection || value === '') input.removeAttribute('aria-invalid');
                else input.setAttribute('aria-invalid', 'true');
            }

            function closeMenu(restoreSelection) {
                isOpen = false;
                if (typeof menu.hidePopover === 'function' && menu.matches(':popover-open')) menu.hidePopover();
                menu.hidden = true;
                if (activeSearchableSelectPosition === positionMenu) activeSearchableSelectPosition = null;
                input.setAttribute('aria-expanded', 'false');
                toggle.setAttribute('aria-expanded', 'false');
                wrapper.classList.remove('is-open');
                activeIndex = -1;
                if (restoreSelection) {
                    var current = select.options[select.selectedIndex];
                    input.value = current && current.value ? current.textContent.trim() : '';
                }
                setValidity();
            }

            if (owningDialog) owningDialog.addEventListener('close', function () { closeMenu(true); });

            function chooseOption(option) {
                if (!option || option.disabled) return;
                select.value = option.value;
                input.value = option.value ? option.textContent.trim() : '';
                closeMenu(false);
                setValidity();
                select.dispatchEvent(new Event('change', { bubbles: true }));
            }

            function renderOptions() {
                var current = select.options[select.selectedIndex];
                var query = current && current.value && input.value === current.textContent.trim() ? '' : normalize(input.value);
                visibleOptions = Array.prototype.filter.call(select.options, function (option) {
                    return !option.disabled && normalize(option.textContent).indexOf(query) !== -1;
                });
                menu.replaceChildren();
                activeIndex = -1;
                if (!visibleOptions.length) {
                    var empty = document.createElement('div');
                    empty.className = 'searchable-select-empty';
                    empty.textContent = 'No matching options';
                    menu.appendChild(empty);
                    return;
                }
                visibleOptions.forEach(function (option, index) {
                    var item = document.createElement('button');
                    item.type = 'button';
                    item.className = 'searchable-select-option';
                    item.setAttribute('role', 'option');
                    item.setAttribute('aria-selected', option.value === select.value ? 'true' : 'false');
                    item.dataset.optionIndex = String(index);
                    var text = document.createElement('span');
                    text.textContent = option.textContent.trim();
                    item.appendChild(text);
                    if (option.value === select.value) {
                        var check = document.createElement('span');
                        check.className = 'searchable-select-check';
                        check.setAttribute('aria-hidden', 'true');
                        check.textContent = '✓';
                        item.appendChild(check);
                    }
                    item.addEventListener('mousedown', function (event) { event.preventDefault(); });
                    item.addEventListener('click', function () { chooseOption(option); input.focus(); });
                    menu.appendChild(item);
                });
            }

            function openMenu(clearSearch) {
                if (input.disabled) return;
                isOpen = true;
                menu.hidden = false;
                if (typeof menu.showPopover === 'function' && !menu.matches(':popover-open')) menu.showPopover();
                activeSearchableSelectPosition = positionMenu;
                input.setAttribute('aria-expanded', 'true');
                toggle.setAttribute('aria-expanded', 'true');
                wrapper.classList.add('is-open');
                if (clearSearch) input.value = '';
                renderOptions();
                positionMenu();
            }

            input.addEventListener('focus', function () {
                openMenu(false);
            });
            input.addEventListener('input', function () {
                if (!isOpen) openMenu(false);
                select.value = '';
                renderOptions();
                setValidity();
            });
            input.addEventListener('keydown', function (event) {
                if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                    if (!isOpen) openMenu(false);
                    if (visibleOptions.length) {
                        event.preventDefault();
                        activeIndex = event.key === 'ArrowDown'
                            ? Math.min(activeIndex + 1, visibleOptions.length - 1)
                            : Math.max(activeIndex < 0 ? visibleOptions.length - 1 : activeIndex - 1, 0);
                        Array.prototype.forEach.call(menu.querySelectorAll('.searchable-select-option'), function (item, index) {
                            item.classList.toggle('is-active', index === activeIndex);
                            if (index === activeIndex) item.scrollIntoView({ block: 'nearest' });
                        });
                    }
                } else if (event.key === 'Enter' && isOpen) {
                    event.preventDefault();
                    chooseOption(visibleOptions[activeIndex >= 0 ? activeIndex : 0]);
                } else if (event.key === 'Escape' && isOpen) {
                    event.preventDefault();
                    closeMenu(true);
                }
            });
            input.addEventListener('blur', function () {
                window.setTimeout(function () {
                    if (!wrapper.contains(document.activeElement)) closeMenu(true);
                }, 100);
            });
            toggle.addEventListener('click', function () {
                if (isOpen) {
                    closeMenu(true);
                } else {
                    input.focus();
                    openMenu(false);
                }
            });
            select.addEventListener('change', function () {
                var current = select.options[select.selectedIndex];
                if (!isOpen) input.value = current && current.value ? current.textContent.trim() : '';
                setValidity();
            });
            setValidity();
        });
    }

    function enhancePageHeadings(root) {
        if (!root) {
            return;
        }
        Array.prototype.forEach.call(root.querySelectorAll('.page-heading'), function (heading) {
            if (heading.querySelector('.page-breadcrumb')) {
                return;
            }
            var breadcrumb = document.createElement('nav');
            breadcrumb.className = 'page-breadcrumb';
            breadcrumb.setAttribute('aria-label', 'Breadcrumb');
            var home = document.createElement('a');
            home.href = 'index.php';
            home.textContent = 'Workspace';
            var separator = document.createElement('span');
            separator.setAttribute('aria-hidden', 'true');
            separator.textContent = '/';
            var current = document.createElement('span');
            current.setAttribute('aria-current', 'page');
            current.textContent = document.title.replace(/\s·\sAssetTrack$/, '') || 'Current page';
            breadcrumb.append(home, separator, current);
            var headingContent = heading.firstElementChild;
            if (headingContent) {
                headingContent.insertBefore(breadcrumb, headingContent.firstChild);
            }
        });
    }

    function initializeFormProgress(root) {
        if (!root) {
            return;
        }
        Array.prototype.forEach.call(root.querySelectorAll('form[data-track-completion]'), function (form) {
            if (form.dataset.completionInitialized === 'true') {
                return;
            }
            form.dataset.completionInitialized = 'true';
            var summary = form.querySelector('[data-form-progress]');
            var track = summary && summary.querySelector('[role="progressbar"]');
            var fill = track && track.querySelector('span');
            var count = summary && summary.querySelector('[data-form-progress-count]');
            var message = summary && summary.querySelector('[data-form-progress-message]');

            function refresh() {
                if (!summary || !track || !fill || !count || !message) {
                    return;
                }
                var required = Array.prototype.slice.call(form.querySelectorAll('[required]')).filter(function (field) {
                    return !field.disabled && field.type !== 'hidden';
                });
                var completed = required.filter(function (field) {
                    return field.value.trim() !== '' && field.validity.valid;
                }).length;
                var percent = required.length ? Math.round((completed / required.length) * 100) : 100;
                fill.style.width = percent + '%';
                track.setAttribute('aria-valuenow', String(percent));
                count.textContent = completed + ' of ' + required.length + ' required details';
                message.textContent = percent === 100
                    ? 'Required details are ready. Add any extra information, then save.'
                    : 'Complete the required details to finish this record.';
            }

            form.addEventListener('input', refresh);
            form.addEventListener('change', refresh);
            form.addEventListener('input', function () { form.dataset.dirty = 'true'; });
            form.addEventListener('change', function () { form.dataset.dirty = 'true'; });
            refresh();
        });
    }

    function initializePrivilegeManagers(root) {
        if (!root) return;
        var managers = [];
        if (root.matches && root.matches('[data-privilege-manager]')) managers.push(root);
        managers = managers.concat(Array.prototype.slice.call(root.querySelectorAll('[data-privilege-manager]')));
        managers.forEach(function (manager) {
            if (manager.dataset.privilegeManagerReady === 'true') return;
            manager.dataset.privilegeManagerReady = 'true';
            var list = manager.querySelector('[data-privilege-list]');
            var searchInput = manager.querySelector('[data-privilege-search]');
            var count = manager.querySelector('[data-privilege-count]');
            var checkboxes = Array.prototype.slice.call(manager.querySelectorAll('input[type="checkbox"][name="privileges[]"]'));
            if (!list || !searchInput || !count) return;
            function updateCount() {
                var selected = checkboxes.filter(function (checkbox) { return checkbox.checked; }).length;
                count.textContent = selected + ' of ' + checkboxes.length + ' selected';
            }
            function filterOptions() {
                var query = normalize(searchInput.value);
                Array.prototype.forEach.call(list.querySelectorAll('.privilege-option'), function (option) {
                    option.hidden = query !== '' && normalize(option.textContent).indexOf(query) === -1;
                });
            }
            searchInput.addEventListener('input', filterOptions);
            list.addEventListener('change', updateCount);
            var selectAll = manager.querySelector('[data-select-all-privileges]');
            var clearAll = manager.querySelector('[data-clear-all-privileges]');
            if (selectAll) selectAll.addEventListener('click', function () { checkboxes.forEach(function (checkbox) { checkbox.checked = true; }); updateCount(); });
            if (clearAll) clearAll.addEventListener('click', function () { checkboxes.forEach(function (checkbox) { checkbox.checked = false; }); updateCount(); });
            filterOptions();
            updateCount();
        });
    }

    function initializeTableTools(root) {
        if (!root) return;
        var tables = [];
        if (root.matches && root.matches('.table-wrap table:not([data-no-table-tools])')) tables.push(root);
        tables = tables.concat(Array.prototype.slice.call(root.querySelectorAll('.table-wrap table:not([data-no-table-tools])')));
        tables.forEach(function (table) {
            if (table.dataset.tableToolsReady === 'true') return;
            var body = table.tBodies[0];
            var header = table.tHead && table.tHead.rows.length ? table.tHead.rows[table.tHead.rows.length - 1] : null;
            if (!body || !header) return;
            var rows = Array.prototype.slice.call(body.rows).filter(function (row) { return !row.classList.contains('empty'); });
            if (rows.length < 2) return;
            table.dataset.tableToolsReady = 'true';

            function cellText(cell) {
                if (!cell) return '';
                var copy = cell.cloneNode(true);
                copy.querySelectorAll('button, select, input[type="hidden"], input[type="submit"], textarea').forEach(function (node) { node.remove(); });
                var selectedValues = Array.prototype.map.call(cell.querySelectorAll('select'), function (select) {
                    return select.options[select.selectedIndex] ? select.options[select.selectedIndex].textContent : '';
                });
                var enteredValues = Array.prototype.map.call(cell.querySelectorAll('input:not([type="hidden"]):not([type="submit"]):not([type="password"])'), function (input) { return input.value; });
                return normalize(copy.textContent + ' ' + selectedValues.join(' ') + ' ' + enteredValues.join(' '));
            }

            var tools = document.createElement('div');
            tools.className = 'table-tools';
            tools.setAttribute('role', 'search');
            var searchLabel = document.createElement('label');
            searchLabel.className = 'table-tools-search';
            var search = document.createElement('input');
            search.type = 'search';
            search.placeholder = 'Search this list…';
            search.setAttribute('aria-label', 'Search table records');
            search.autocomplete = 'off';
            searchLabel.appendChild(search);
            tools.appendChild(searchLabel);

            var filters = [];
            Array.prototype.forEach.call(header.cells, function (heading, columnIndex) {
                var title = (heading.textContent || '').trim().replace(/\s+/g, ' ');
                if (!title || !/(status|role|location|department|category|type|approval|review|condition|verification|progress)/i.test(title)) return;
                var values = new Map();
                rows.forEach(function (row) {
                    var label = (row.cells[columnIndex] && row.cells[columnIndex].textContent || '').trim().replace(/\s+/g, ' ');
                    if (!label || label === '—' || label === '-') return;
                    var key = normalize(label);
                    if (key && !values.has(key)) values.set(key, label);
                });
                if (values.size < 2 || values.size > 20) return;
                var filterLabel = document.createElement('label');
                filterLabel.className = 'table-tools-filter';
                var accessible = document.createElement('span');
                accessible.className = 'sr-only';
                accessible.textContent = 'Filter by ' + title;
                var select = document.createElement('select');
                select.setAttribute('aria-label', 'Filter by ' + title);
                var allOption = document.createElement('option');
                allOption.value = '';
                allOption.textContent = 'All ' + title.toLowerCase();
                select.appendChild(allOption);
                values.forEach(function (label, key) {
                    var option = document.createElement('option');
                    option.value = key;
                    option.textContent = label.length > 48 ? label.slice(0, 45) + '…' : label;
                    select.appendChild(option);
                });
                filterLabel.append(accessible, select);
                tools.appendChild(filterLabel);
                filters.push({ column: columnIndex, select: select });
            });

            var resultCount = document.createElement('span');
            resultCount.className = 'table-tools-count';
            resultCount.setAttribute('aria-live', 'polite');
            tools.appendChild(resultCount);
            var clear = document.createElement('button');
            clear.type = 'button';
            clear.className = 'table-tools-clear';
            clear.textContent = 'Clear';
            clear.hidden = true;
            tools.appendChild(clear);
            var wrap = table.closest('.table-wrap');
            if (wrap) wrap.parentNode.insertBefore(tools, wrap);
            initializeSearchableSelects(tools);

            var noMatches = document.createElement('tr');
            noMatches.className = 'table-tools-empty';
            noMatches.hidden = true;
            var emptyCell = document.createElement('td');
            emptyCell.className = 'empty';
            emptyCell.colSpan = header.cells.length;
            emptyCell.textContent = 'No rows match your search or filters.';
            noMatches.appendChild(emptyCell);
            body.appendChild(noMatches);

            function applyFilters() {
                var query = normalize(search.value);
                var visible = 0;
                rows.forEach(function (row) {
                    var searchText = Array.prototype.map.call(row.cells, cellText).join(' ');
                    var matches = query === '' || searchText.indexOf(query) !== -1;
                    filters.forEach(function (filter) {
                        if (filter.select.value && cellText(row.cells[filter.column]).indexOf(filter.select.value) === -1) matches = false;
                    });
                    row.hidden = !matches;
                    if (matches) visible += 1;
                });
                noMatches.hidden = visible !== 0;
                resultCount.textContent = visible + ' of ' + rows.length + ' rows on this page';
                clear.hidden = query === '' && filters.every(function (filter) { return filter.select.value === ''; });
            }
            search.addEventListener('input', applyFilters);
            filters.forEach(function (filter) { filter.select.addEventListener('change', applyFilters); });
            clear.addEventListener('click', function () {
                search.value = '';
                filters.forEach(function (filter) {
                    filter.select.value = '';
                    filter.select.dispatchEvent(new Event('change', { bubbles: true }));
                });
                applyFilters();
                search.focus();
            });
            applyFilters();
        });
    }

    initializeSearchableSelects(main || document);
    enhancePageHeadings(main || document);
    initializeFormProgress(main || document);
    initializePrivilegeManagers(main || document);
    initializeTableTools(main || document);
    showPageToasts(main || document.querySelector('.login-wrap'));

    function activateLoading(generation) {
        if (generation !== loadingGeneration) {
            return;
        }
        if (main) {
            main.classList.add('is-loading');
        }
        if (preloader) {
            preloader.classList.add('is-active');
            preloader.setAttribute('aria-hidden', 'false');
            if (typeof preloader.showModal === 'function' && !preloader.open) preloader.showModal();
        }
    }

    function setLoading(loading, immediate) {
        window.clearTimeout(loadingTimer);
        if (loading) {
            loadingStartedAt = Date.now();
            loadingGeneration += 1;
            if (main) {
                main.setAttribute('aria-busy', 'true');
            }
            if (immediate) {
                activateLoading(loadingGeneration);
            } else {
                var generation = loadingGeneration;
                loadingTimer = window.setTimeout(function () {
                    activateLoading(generation);
                }, 120);
            }
            return;
        }

        var currentGeneration = loadingGeneration;
        var isVisible = preloader && preloader.classList.contains('is-active');
        var remaining = isVisible ? Math.max(0, 650 - (Date.now() - loadingStartedAt)) : 0;
        loadingTimer = window.setTimeout(function () {
            if (currentGeneration !== loadingGeneration) {
                return;
            }
            if (main) {
                main.classList.remove('is-loading');
                main.setAttribute('aria-busy', 'false');
            }
            if (preloader) {
                preloader.classList.remove('is-active');
                preloader.setAttribute('aria-hidden', 'true');
                if (typeof preloader.close === 'function' && preloader.open) preloader.close();
            }
        }, remaining);
    }

    if (preloader) {
        setLoading(true, true);
        var finishInitialLoad = function () { setLoading(false); };
        if (document.readyState === 'complete') {
            finishInitialLoad();
        } else {
            window.addEventListener('load', finishInitialLoad, { once: true });
        }
    }

    function showRequestError(message) {
        window.toastr.error(message);
    }

    function actionFormSignature(form) {
        return Array.prototype.map.call(form.querySelectorAll('input[type="hidden"]'), function (input) {
            var name = input.name || '';
            if (!name || /csrf/i.test(name) || name === 'return_page') {
                return null;
            }
            return name + '=' + input.value;
        }).filter(Boolean).sort().join('&');
    }

    function tableHeaderSignature(table) {
        var head = table && table.querySelector('thead');
        return head ? normalize(head.textContent) : '';
    }

    function updateActionRow(form, parsedDocument) {
        var currentRow = form && form.closest('tr');
        var currentTable = currentRow && currentRow.closest('table');
        var currentContainer = main && main.querySelector('.container');
        if (!currentRow || !currentTable || !currentContainer) {
            return false;
        }

        var signature = tableHeaderSignature(currentTable);
        var matchingTables = Array.prototype.filter.call(parsedDocument.querySelectorAll('.main-content .container table'), function (table) {
            return tableHeaderSignature(table) === signature;
        });
        var currentTables = Array.prototype.filter.call(currentContainer.querySelectorAll('table'), function (table) {
            return tableHeaderSignature(table) === signature;
        });
        var tableIndex = currentTables.indexOf(currentTable);
        var updatedTable = matchingTables[tableIndex];
        if (!updatedTable) {
            return false;
        }

        var formSignature = actionFormSignature(form);
        var updatedRow = null;
        Array.prototype.some.call(updatedTable.querySelectorAll('tbody tr'), function (row) {
            var matched = Array.prototype.some.call(row.querySelectorAll('form'), function (candidate) {
                return actionFormSignature(candidate) === formSignature;
            });
            if (matched) {
                updatedRow = row;
                return true;
            }
            return false;
        });

        if (updatedRow) {
            var replacement = document.importNode(updatedRow, true);
            currentRow.replaceWith(replacement);
            if (replacement) {
                initializeSearchableSelects(replacement);
                initializePrivilegeManagers(replacement);
            }
        } else {
            var emptyRow = updatedTable.querySelector('tbody tr .empty');
            if (emptyRow) {
                currentRow.replaceWith(document.importNode(emptyRow.closest('tr'), true));
            } else {
                currentRow.remove();
            }
        }
        return true;
    }

    function updateCurrentMenu(url, routePage, routeReport) {
        var destination = new URL(url, window.location.href);
        var targetPage = routePage || destination.searchParams.get('page') || 'dashboard';
        var targetReport = routeReport || destination.searchParams.get('report') || '';
        var isAssetSection = ['asset', 'asset_assignment', 'asset_maintenance_request', 'asset_purchase_request', 'asset_disposal', 'asset_maintenance_history', 'asset_request_history', 'asset_condition_review'].indexOf(targetPage) !== -1;
        items.forEach(function (item) {
            var href = new URL(item.href, window.location.href);
            var itemPage = item.dataset.routePage || href.searchParams.get('page') || 'dashboard';
            var itemReport = item.dataset.routeReport || href.searchParams.get('report') || '';
            var active = (itemPage === targetPage && (itemPage !== 'report' || itemReport === targetReport))
                || (itemPage === 'assets' && isAssetSection)
                || (itemPage === 'asset_form' && targetPage === 'asset_form');
            if (active) {
                item.setAttribute('aria-current', 'page');
            } else {
                item.removeAttribute('aria-current');
            }
        });
    }

    function loadPage(url, options) {
        options = options || {};
        if (activeRequest) {
            activeRequest.abort();
        }
        var request = new AbortController();
        activeRequest = request;
        setLoading(true);

        return fetch(url, {
            method: options.method || 'GET',
            body: options.body || undefined,
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'text/html',
                'X-AssetTrack-Row-Return': options.rowForm ? (window.location.pathname + window.location.search) : ''
            },
            credentials: 'same-origin',
            signal: request.signal
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('The request could not be completed (' + response.status + ').');
            }
            return response.text().then(function (html) {
                return { html: html, url: response.url };
            });
        }).then(function (result) {
            var parsed = new DOMParser().parseFromString(result.html, 'text/html');
            var nextMain = parsed.querySelector('.main-content');
            var nextContainer = nextMain && nextMain.querySelector('.container');
            var currentContainer = main && main.querySelector('.container');

            if (!nextContainer || !currentContainer) {
                window.location.assign(result.url || url);
                return;
            }

            if (options.rowForm && updateActionRow(options.rowForm, parsed)) {
                main.setAttribute('data-toast-success', nextMain.getAttribute('data-toast-success') || '');
                main.setAttribute('data-toast-error', nextMain.getAttribute('data-toast-error') || '');
                showPageToasts(main);
                return;
            }

            currentContainer.innerHTML = nextContainer.innerHTML;
            initializeSearchableSelects(currentContainer);
            initializeFormProgress(currentContainer);
            initializePrivilegeManagers(currentContainer);
            initializeTableTools(currentContainer);
            if (options.preserveFilterFocus && pendingFilterFocus) {
                var restoredField = currentContainer.querySelector('[data-auto-submit] [name="' + pendingFilterFocus.name.replace(/"/g, '\\"') + '"]');
                if (restoredField) {
                    restoredField.focus({ preventScroll: true });
                    if (typeof restoredField.setSelectionRange === 'function' && pendingFilterFocus.start !== null) {
                        restoredField.setSelectionRange(pendingFilterFocus.start, pendingFilterFocus.end);
                    }
                }
                pendingFilterFocus = null;
            }
            main.setAttribute('data-toast-success', nextMain.getAttribute('data-toast-success') || '');
            main.setAttribute('data-toast-error', nextMain.getAttribute('data-toast-error') || '');
            showPageToasts(main);
            var title = nextMain.getAttribute('data-page-title');
            if (title) {
                document.title = title + ' · AssetTrack';
                main.setAttribute('data-page-title', title);
            }
            enhancePageHeadings(currentContainer);
            var nextUrlObject = new URL(result.url || url, window.location.href);
            var requestedUrl = new URL(url, window.location.href);
            if (requestedUrl.hash) {
                nextUrlObject.hash = requestedUrl.hash;
            }
            var nextUrl = nextUrlObject.href;
            addPageTargets({ href: nextUrl, dataset: { pageTitle: title || main.dataset.pageTitle || document.title } }, main.outerHTML, 10000000 + pageIndex.length);
            if (options.history !== false) {
                window.history.pushState({}, '', nextUrl);
            }
            updateCurrentMenu(nextUrl, nextMain.dataset.routePage, nextMain.dataset.routeReport);
            if (options.scroll !== false && !options.preserveFilterFocus) {
                if (requestedUrl.hash.indexOf('#search=') === 0) {
                    window.setTimeout(focusSearchTarget, 30);
                } else {
                    window.scrollTo(0, 0);
                }
            }
        }).catch(function (error) {
            if (error.name !== 'AbortError') {
                showRequestError(error.message || 'Something went wrong. Please try again.');
            }
        }).finally(function () {
            if (activeRequest === request) {
                activeRequest = null;
                setLoading(false);
            }
        });
    }

    function internalPageLink(anchor) {
        if (!anchor || anchor.target || anchor.hasAttribute('download')) {
            return false;
        }
        var url = new URL(anchor.href, window.location.href);
        var applicationPath = new URL('index.php', window.location.href).pathname;
        return url.origin === window.location.origin
            && url.pathname === applicationPath
            && (!url.hash || url.hash.indexOf('#search=') === 0)
            && (url.pathname.endsWith('/index.php') || url.pathname === '/index.php');
    }

    function openDiscardChangesDialog(onDiscard) {
        var existingDialog = document.querySelector('.confirm-overlay');
        if (existingDialog) {
            return;
        }
        var previousFocus = document.activeElement;
        var overlay = document.createElement('div');
        overlay.className = 'confirm-overlay';
        overlay.setAttribute('role', 'presentation');
        var dialog = document.createElement('section');
        dialog.className = 'confirm-dialog';
        dialog.setAttribute('role', 'alertdialog');
        dialog.setAttribute('aria-modal', 'true');
        dialog.setAttribute('aria-labelledby', 'confirm-dialog-title');
        dialog.setAttribute('aria-describedby', 'confirm-dialog-message');
        var mark = document.createElement('span');
        mark.className = 'confirm-dialog-mark';
        mark.setAttribute('aria-hidden', 'true');
        mark.textContent = '!';
        var copy = document.createElement('div');
        copy.className = 'confirm-dialog-copy';
        var title = document.createElement('h2');
        title.id = 'confirm-dialog-title';
        title.textContent = 'Discard asset changes?';
        var message = document.createElement('p');
        message.id = 'confirm-dialog-message';
        message.textContent = 'Your unsaved changes will be lost if you leave this page.';
        copy.append(title, message);
        var actions = document.createElement('div');
        actions.className = 'confirm-dialog-actions';
        var stayButton = document.createElement('button');
        stayButton.type = 'button';
        stayButton.className = 'button secondary';
        stayButton.textContent = 'Stay here';
        var discardButton = document.createElement('button');
        discardButton.type = 'button';
        discardButton.className = 'button danger';
        discardButton.textContent = 'Discard changes';
        actions.append(stayButton, discardButton);
        dialog.append(mark, copy, actions);
        overlay.appendChild(dialog);

        function closeDialog() {
            document.removeEventListener('keydown', handleKeydown);
            overlay.remove();
            if (previousFocus && typeof previousFocus.focus === 'function') {
                previousFocus.focus();
            }
        }
        function handleKeydown(event) {
            if (event.key === 'Escape') {
                event.preventDefault();
                closeDialog();
            } else if (event.key === 'Tab') {
                var focusables = [stayButton, discardButton];
                var currentIndex = focusables.indexOf(document.activeElement);
                if (event.shiftKey && currentIndex <= 0) {
                    event.preventDefault();
                    discardButton.focus();
                } else if (!event.shiftKey && currentIndex === focusables.length - 1) {
                    event.preventDefault();
                    stayButton.focus();
                }
            }
        }
        stayButton.addEventListener('click', closeDialog);
        discardButton.addEventListener('click', function () {
            closeDialog();
            onDiscard();
        });
        overlay.addEventListener('click', function (event) {
            if (event.target === overlay) {
                closeDialog();
            }
        });
        document.addEventListener('keydown', handleKeydown);
        document.body.appendChild(overlay);
        stayButton.focus();
    }

    document.addEventListener('click', function (event) {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }
        var anchor = event.target.closest('a[href]');
        if (!internalPageLink(anchor)) {
            return;
        }
        var dirtyForm = main && main.querySelector('form[data-track-completion][data-dirty="true"]');
        if (dirtyForm) {
            event.preventDefault();
            openDiscardChangesDialog(function () { loadPage(anchor.href); });
            return;
        }
        event.preventDefault();
        loadPage(anchor.href);
    });

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!main || !main.contains(form) || form.hasAttribute('data-no-ajax')) {
            return;
        }
        var method = (form.method || 'get').toUpperCase();
        if (method !== 'GET' && method !== 'POST') {
            return;
        }
        window.clearTimeout(autoFilterTimers.get(form));

        event.preventDefault();
        var formData = new FormData(form);
        if (event.submitter && event.submitter.name && !formData.has(event.submitter.name)) {
            formData.append(event.submitter.name, event.submitter.value);
        }
        if (form.hasAttribute('data-auto-submit')) form.dataset.autoSubmitLastSignature = autoFilterSignature(form, event.submitter);
        var explicitAction = form.getAttribute('action');
        var action = new URL(explicitAction || 'index.php', window.location.href);

        if (method === 'GET') {
            var preserveFilterFocus = form.dataset.autoFiltering === 'true';
            form.dataset.autoFiltering = 'false';
            var encodingSequence = ++queryEncodingSequence;
            fetch('encrypt_query.php', {
                method: 'POST',
                body: formData,
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
            }).then(function (response) {
                if (!response.ok) throw new Error('Search filters could not be prepared. Please reload and try again.');
                return response.json();
            }).then(function (result) {
                if (encodingSequence !== queryEncodingSequence) return;
                loadPage(new URL(result.url, window.location.href).href, { preserveFilterFocus: preserveFilterFocus });
            }).catch(function (error) {
                if (encodingSequence === queryEncodingSequence) showRequestError(error.message);
            });
        } else {
            if (!explicitAction) {
                action.search = window.location.search;
            }
            var actionRowForm = form.closest('tr') ? form : null;
            loadPage(action.href, { method: method, body: formData, rowForm: actionRowForm });
        }
    });

    document.addEventListener('click', function (event) {
        var openRecallDialog = event.target.closest('[data-open-recall-dialog]');
        if (openRecallDialog) {
            var recallDialog = document.getElementById(openRecallDialog.dataset.openRecallDialog);
            if (recallDialog && !recallDialog.open) {
                var transferIdField = recallDialog.querySelector('[name="transfer_id"]');
                var transferAssetField = recallDialog.querySelector('[name="asset_id"]');
                var transferRecallNote = recallDialog.querySelector('[name="recall_note"]');
                if (transferIdField && openRecallDialog.dataset.transferId) transferIdField.value = openRecallDialog.dataset.transferId;
                if (transferAssetField && openRecallDialog.dataset.assetId) transferAssetField.value = openRecallDialog.dataset.assetId;
                if (transferRecallNote) transferRecallNote.value = '';
                recallDialog.showModal();
                var recallNote = recallDialog.querySelector('[name="recall_note"]');
                if (recallNote) recallNote.focus();
            }
            return;
        }
        if (event.target.closest('[data-close-recall-dialog]')) {
            var activeRecallDialog = event.target.closest('dialog.recall-dialog');
            if (activeRecallDialog && activeRecallDialog.open) activeRecallDialog.close();
            return;
        }
        var openPerson = event.target.closest('[data-open-person-dialog]');
        if (openPerson) {
            var personDialog = document.getElementById('person-create-dialog');
            if (personDialog && !personDialog.open) {
                personDialog.showModal();
                var personName = personDialog.querySelector('#new-person-name');
                if (personName) personName.focus();
            }
            return;
        }
        if (event.target.closest('[data-close-person-dialog]')) {
            var closePersonDialog = document.getElementById('person-create-dialog');
            if (closePersonDialog && closePersonDialog.open) closePersonDialog.close();
            return;
        }
        var openDepartment = event.target.closest('[data-open-department-move]');
        if (openDepartment) {
            var departmentDialog = document.getElementById('department-move-dialog');
            if (!departmentDialog) return;
            departmentDialog.querySelector('#department-move-id').value = openDepartment.dataset.departmentId;
            departmentDialog.querySelector('#department-move-name').textContent = openDepartment.dataset.departmentName;
            departmentDialog.querySelector('#department-current-location').textContent = 'Current location: ' + openDepartment.dataset.currentLocation;
            var newLocation = departmentDialog.querySelector('select[name="location_id"]');
            newLocation.value = '';
            newLocation.dispatchEvent(new Event('change', { bubbles: true }));
            departmentDialog.querySelector('textarea[name="reason"]').value = '';
            departmentDialog.showModal();
            return;
        }
        if (event.target.closest('[data-close-department-move]')) {
            var closeDepartmentDialog = document.getElementById('department-move-dialog');
            if (closeDepartmentDialog && closeDepartmentDialog.open) closeDepartmentDialog.close();
            return;
        }
        if (event.target.matches('#person-create-dialog') && event.target.open) event.target.close();
        if (event.target.matches('#department-move-dialog') && event.target.open) event.target.close();
    });

    var autoFilterTimers = new WeakMap();
    function autoFilterSignature(form, submitter) {
        var params = new URLSearchParams();
        new FormData(form).forEach(function (value, key) {
            params.append(key, typeof value === 'string' ? value : value.name);
        });
        if (submitter && submitter.name) params.append(submitter.name, submitter.value);
        return params.toString();
    }
    function scheduleAutoFilter(form, delay) {
        window.clearTimeout(autoFilterTimers.get(form));
        var signature = autoFilterSignature(form);
        if (signature === form.dataset.autoSubmitLastSignature) return;
        autoFilterTimers.set(form, window.setTimeout(function () {
            if (form.isConnected && typeof form.requestSubmit === 'function' && autoFilterSignature(form) !== form.dataset.autoSubmitLastSignature) {
                form.dataset.autoSubmitLastSignature = autoFilterSignature(form);
                form.dataset.autoFiltering = 'true';
                form.requestSubmit();
            }
        }, delay));
    }
    document.addEventListener('input', function (event) {
        var field = event.target;
        var form = field.form;
        if (!form || !form.hasAttribute('data-auto-submit') || field.type === 'hidden' || field.type === 'submit' || field.tagName === 'SELECT') {
            return;
        }
        if (field.type === 'search' || field.type === 'text' || field.tagName === 'TEXTAREA') {
            pendingFilterFocus = { name: field.name, start: typeof field.selectionStart === 'number' ? field.selectionStart : null, end: typeof field.selectionEnd === 'number' ? field.selectionEnd : null };
        }
        scheduleAutoFilter(form, 300);
    });
    document.addEventListener('change', function (event) {
        var userSelect = event.target;
        var targetId = userSelect.getAttribute('data-sync-role-target');
        if (!targetId) return;
        var roleSelect = document.getElementById(targetId);
        var selectedUser = userSelect.options[userSelect.selectedIndex];
        var assignedRole = selectedUser && selectedUser.dataset.roleId;
        if (!roleSelect || !assignedRole) return;
        roleSelect.value = assignedRole;
        roleSelect.dispatchEvent(new Event('change', { bubbles: true }));
    });
    document.addEventListener('change', function (event) {
        var field = event.target;
        var form = field.form;
        if (!form || !form.hasAttribute('data-auto-submit') || field.type === 'hidden' || field.type === 'submit') {
            return;
        }
        scheduleAutoFilter(form, 80);
    });

    document.addEventListener('click', function (event) {
        var editButton = event.target.closest('[data-open-role-editor]');
        if (editButton) {
            var dialog = document.getElementById('role-editor-dialog');
            if (!dialog) return;
            var form = dialog.querySelector('form');
            var name = dialog.querySelector('#edit-role-name');
            var description = dialog.querySelector('#edit-role-description');
            var roleId = dialog.querySelector('#edit-role-id');
            var selectedPrivileges = [];
            try { selectedPrivileges = JSON.parse(editButton.dataset.rolePrivileges || '[]'); } catch (error) { selectedPrivileges = []; }
            if (roleId) roleId.value = editButton.dataset.roleId || '';
            if (name) name.value = editButton.dataset.roleName || '';
            if (description) description.value = editButton.dataset.roleDescription || '';
            if (form) {
                form.querySelectorAll('input[name="privileges[]"]').forEach(function (checkbox) {
                    checkbox.checked = selectedPrivileges.indexOf(checkbox.value) !== -1;
                });
                var search = form.querySelector('[data-privilege-search]');
                if (search) {
                    search.value = '';
                    search.dispatchEvent(new Event('input', { bubbles: true }));
                }
                var firstCheckbox = form.querySelector('input[name="privileges[]"]');
                if (firstCheckbox) firstCheckbox.dispatchEvent(new Event('change', { bubbles: true }));
            }
            if (!dialog.open) dialog.showModal();
            if (name) name.focus();
            return;
        }
        if (event.target.closest('[data-close-role-editor]')) {
            var activeDialog = event.target.closest('dialog.role-editor-dialog');
            if (activeDialog && activeDialog.open) activeDialog.close();
        }
    });

    document.addEventListener('change', function (event) {
        if (event.target.name !== 'prefix_id') {
            return;
        }
        var preview = document.getElementById('asset_tag_preview');
        var option = event.target.options[event.target.selectedIndex];
        if (!preview || !option || !option.value) {
            if (preview) {
                preview.textContent = 'Choose a valid prefix to preview the next tag';
                preview.classList.remove('is-generated');
            }
            return;
        }
        var number = String(option.dataset.next).padStart(Number(option.dataset.padding), '0');
        preview.textContent = option.dataset.prefix + number;
        preview.classList.add('is-generated');
    });

    window.addEventListener('popstate', function () {
        loadPage(window.location.href, { history: false });
    });
}());
