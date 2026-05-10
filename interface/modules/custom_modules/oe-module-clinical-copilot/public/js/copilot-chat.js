(function () {
    'use strict';

    // Load display-formatting utilities (available via copilot-chat-utils.js)
    var _utils = (typeof require === 'function') ? require('./copilot-chat-utils') : window.CopilotChatUtils || {};
    var formatCitationDisplay = _utils.formatCitation || function (c) { return { label: c.tool, body: '' }; };
    var formatStatusLine = _utils.formatStatusLine || function () { return ''; };
    var formatGroupedSources = _utils.formatGroupedSources || function () { return { documents: [], guidelines: [] }; };

    // Bbox data is carried per-citation (citation.bbox) and passed directly
    // to showPdfViewer when a citation is clicked. No global accumulator needed.

    var suggestedPrompts = [
        { label: 'Brief me on this patient', category: 'pre-visit-briefing', autoSubmit: true },
        { label: 'What medications is this patient on?', category: 'medications', autoSubmit: true },
        { label: 'Are there any interactions with [drug]?', category: 'medications', autoSubmit: false },
        { label: 'What are the latest labs?', category: 'labs', autoSubmit: true },
        { label: 'Any abnormal results?', category: 'labs', autoSubmit: true },
        { label: 'Show me the A1c trend', category: 'labs', autoSubmit: true },
        { label: 'When was the last visit?', category: 'visit-history', autoSubmit: true },
        { label: 'What did we discuss last time?', category: 'visit-history', autoSubmit: true },
        { label: 'Has this patient been seen in the ER?', category: 'visit-history', autoSubmit: true },
        { label: "What's due for this patient?", category: 'preventive-care', autoSubmit: true },
        { label: 'Are any screenings or immunizations overdue?', category: 'preventive-care', autoSubmit: true },
        { label: 'How has the blood pressure been tracking?', category: 'vitals', autoSubmit: true },
        { label: 'Show me the weight trend over the last year', category: 'vitals', autoSubmit: true },
        { label: 'Has the BMI changed since we started [medication]?', category: 'vitals', autoSubmit: false }
    ];
    var categoryLabels = {
        'pre-visit-briefing': 'Pre-Visit',
        medications: 'Medications',
        labs: 'Labs',
        'visit-history': 'Visit History',
        'preventive-care': 'Preventive Care',
        vitals: 'Vitals'
    };

    /** Display label for check_drug_interactions (footer tags, popups). Matches copilot-chat-utils. */
    var FDA_RXNORM_INTERACTION_SOURCE_LABEL = 'FDA Drug Label (openFDA) · RxNorm (RxNav)';

    var toolDisplayNames = {
        get_patient_demographics: 'Patient Record',
        get_active_medications: 'Medication Records',
        get_problem_list: 'Problem List',
        get_allergies: 'Allergy Records',
        get_recent_labs: 'Lab Results',
        get_vital_signs: 'Vital Signs',
        get_encounter_history: 'Encounter History',
        get_immunizations: 'Immunization Records',
        get_preventive_care_gaps: 'Preventive Care Guidelines',
        check_drug_interactions: FDA_RXNORM_INTERACTION_SOURCE_LABEL
    };

    var root = document.getElementById('clinical-copilot-root');
    if (!root) {
        return;
    }

    var pid = String(root.dataset.pid || '0');
    // Resolve the OpenEMR web root for building document URLs (set by renderWidget)
    var webRoot = root.dataset.webRoot || '';
    var state = {
        conversationId: '',
        pid: pid,
        isLoading: false,
        lastUserMessage: '',
        hadHistoryFromServer: false,
        loadingNode: null,
        lastExtractionDebug: null  // stores the most recent extraction result for the dev debug panel
    };
    var conversationStorageKey = 'clinicalCopilotConversation:' + state.pid;
    var BRIEFING_CACHE_VERSION = 5;
    var briefingCacheKey = 'clinicalCopilotBriefing:v' + BRIEFING_CACHE_VERSION + ':' + state.pid;

    renderShell();

    var historyEl = document.getElementById('copilot-history');
    var messageInput = document.getElementById('copilot-message');
    var sendButton = document.getElementById('copilot-send');
    var newButton = document.getElementById('copilot-new');
    var historyButton = document.getElementById('copilot-history-btn');
    var clearButton = document.getElementById('copilot-clear');
    var retryButton = document.getElementById('copilot-retry');
    var suggestionsEl = document.getElementById('copilot-suggestions');

    var minimizeButton = document.getElementById('copilot-minimize');
    var collapsedStorageKey = 'clinicalCopilotCollapsed:' + state.pid;

    function isCollapsed() {
        return root.classList.contains('copilot-collapsed');
    }

    function setCollapsed(collapsed) {
        if (collapsed) {
            root.classList.add('copilot-collapsed');
            if (minimizeButton) { minimizeButton.innerHTML = '&#x002B;'; minimizeButton.title = 'Expand'; }
        } else {
            root.classList.remove('copilot-collapsed');
            if (minimizeButton) { minimizeButton.innerHTML = '&#x2212;'; minimizeButton.title = 'Minimize'; }
        }
        try { sessionStorage.setItem(collapsedStorageKey, collapsed ? '1' : '0'); } catch (e) {}
    }

    // Restore collapsed state
    (function () {
        try {
            if (sessionStorage.getItem(collapsedStorageKey) === '1') {
                setCollapsed(true);
            }
        } catch (e) {}
    })();

    if (minimizeButton) {
        minimizeButton.addEventListener('click', function () {
            setCollapsed(!isCollapsed());
        });
    }

    // Delegated toggle for collapsible section chips (Patient Data, Clinical Guidelines).
    // Using delegation avoids var-closure bugs from the render loop and survives re-renders.
    if (historyEl) {
        historyEl.addEventListener('click', function (e) {
            var chip = e.target.closest('.copilot-section-chip-collapsible');
            if (!chip) { return; }
            var body = chip.nextElementSibling;
            if (!body) { return; }
            var collapsed = body.classList.contains('copilot-section-body-collapsed');
            if (collapsed) {
                body.classList.remove('copilot-section-body-collapsed');
                chip.classList.add('copilot-section-chip-open');
            } else {
                body.classList.add('copilot-section-body-collapsed');
                chip.classList.remove('copilot-section-chip-open');
            }
        });
    }

    var docsButton = document.getElementById('copilot-docs-btn');
    var docsPanel = document.getElementById('copilot-documents-panel');
    var docsPanelActive = false;
    var pdfModal = document.getElementById('copilot-doc-modal');
    var pdfModalClose = document.getElementById('copilot-doc-modal-close');

    function showDocumentsPanel() {
        docsPanelActive = true;
        if (historyEl) { historyEl.style.display = 'none'; }
        if (suggestionsEl) { suggestionsEl.style.display = 'none'; }
        var composer = root.querySelector('.copilot-composer');
        if (composer) { composer.style.display = 'none'; }
        if (docsPanel) { docsPanel.style.display = ''; }
        fetchDocuments();
    }

    function hideDocumentsPanel() {
        docsPanelActive = false;
        if (docsPanel) { docsPanel.style.display = 'none'; }
        if (historyEl) { historyEl.style.display = ''; }
        if (suggestionsEl) { suggestionsEl.style.display = ''; }
        var composer = root.querySelector('.copilot-composer');
        if (composer) { composer.style.display = ''; }
    }

    var pdfViewerActive = false;

    function _normalizePageIndex(value) {
        var parsed = parseInt(value, 10);
        return isNaN(parsed) ? 0 : parsed;
    }

    /**
     * Skip citation highlights that cover most of the page. Extraction can
     * return table-wide or mis-scaled boxes; a large semi-transparent yellow
     * fill reads as a pink/magenta wash over lab PDFs with red table cells.
     */
    function _shouldSkipCopilotPdfHighlight(b, viewportW, viewportH) {
        if (!b || typeof b !== 'object') {
            return true;
        }
        var x0 = Number(b.x0);
        var x1 = Number(b.x1);
        var y0 = Number(b.y0);
        var y1 = Number(b.y1);
        var pw = Number(b.page_width);
        var ph = Number(b.page_height);
        if (!(x1 > x0 && y1 > y0 && pw > 0 && ph > 0)) {
            return true;
        }
        // If coords extend past declared page size, expand reference so area
        // ratio and pixel checks stay meaningful.
        pw = Math.max(pw, x1);
        ph = Math.max(ph, y1);
        var bw = x1 - x0;
        var bh = y1 - y0;
        var pageArea = pw * ph;
        if (pageArea <= 0) {
            return true;
        }
        var areaRatio = (bw * bh) / pageArea;
        // Stricter than the old 0.8 cutoff — near-full-page boxes still slip through at ~0.75.
        if (areaRatio > 0.48) {
            return true;
        }
        if (viewportW > 0 && viewportH > 0) {
            var sx = viewportW / pw;
            var sy = viewportH / ph;
            var pxW = bw * sx;
            var pxH = bh * sy;
            // Reject almost full viewport in both axes (mis-scale); allow wide shallow lab rows.
            if (pxW > viewportW * 0.94 && pxH > viewportH * 0.42) {
                return true;
            }
        }
        return false;
    }

    function showPdfViewer(docId, docName, clickedBbox) {
        var viewer = document.getElementById('copilot-pdf-viewer');
        if (!viewer) { return; }

        // Highlight only the specific bbox from the clicked citation.
        var viewerBboxes = clickedBbox ? [clickedBbox] : [];

        pdfViewerActive = true;
        viewer.style.display = '';
        viewer.innerHTML = '<div class="copilot-pdf-loading">Loading PDF\u2026</div>';
        if (pdfModal) { pdfModal.style.display = 'flex'; }

        var pdfUrl = webRoot + '/controller.php?document&retrieve&patient_id='
            + encodeURIComponent(pid) + '&document_id=' + encodeURIComponent(docId);

        // Restore session before fetching
        if (typeof top !== 'undefined' && typeof top.restoreSession === 'function') {
            top.restoreSession();
        }

        fetch(pdfUrl, { credentials: 'same-origin' })
            .then(function (resp) {
                var ct = resp.headers.get('Content-Type') || '';
                if (ct.indexOf('image/') === 0) {
                    return resp.blob().then(function (blob) {
                        var url = URL.createObjectURL(blob);
                        viewer.innerHTML = '';
                        var title = document.createElement('div');
                        title.className = 'copilot-pdf-title';
                        title.textContent = docName || 'Document';
                        viewer.appendChild(title);
                        var wrapper = document.createElement('div');
                        wrapper.className = 'copilot-pdf-page-wrapper';
                        var img = document.createElement('img');
                        img.className = 'copilot-pdf-canvas';
                        img.src = url;
                        img.style.maxWidth = '100%';
                        img.style.display = 'block';
                        function renderImageHighlights() {
                            var oldHighlights = wrapper.querySelectorAll('.copilot-pdf-highlight');
                            for (var h = 0; h < oldHighlights.length; h++) {
                                oldHighlights[h].remove();
                            }

                            var renderedWidth = img.getBoundingClientRect().width || img.clientWidth || img.naturalWidth;
                            var renderedHeight = img.getBoundingClientRect().height || img.clientHeight || img.naturalHeight;
                            if (!renderedWidth || !renderedHeight) {
                                return;
                            }

                            var pageBboxes = viewerBboxes.filter(function (b) {
                                return _normalizePageIndex(b.page) === 0;
                            });
                            for (var i = 0; i < pageBboxes.length; i++) {
                                var b = pageBboxes[i];
                                var sourceWidth = Number(b.page_width) || img.naturalWidth || renderedWidth;
                                var sourceHeight = Number(b.page_height) || img.naturalHeight || renderedHeight;
                                if (!sourceWidth || !sourceHeight) { continue; }
                                if (_shouldSkipCopilotPdfHighlight(b, renderedWidth, renderedHeight)) {
                                    continue;
                                }

                                var sx = renderedWidth / sourceWidth;
                                var sy = renderedHeight / sourceHeight;
                                var highlight = document.createElement('div');
                                highlight.className = 'copilot-pdf-highlight';
                                highlight.style.left = (b.x0 * sx) + 'px';
                                highlight.style.top = (b.y0 * sy) + 'px';
                                highlight.style.width = ((b.x1 - b.x0) * sx) + 'px';
                                highlight.style.height = ((b.y1 - b.y0) * sy) + 'px';
                                wrapper.appendChild(highlight);
                            }
                        }
                        img.onload = function () {
                            // Wait one frame so the image has measurable layout dimensions.
                            window.requestAnimationFrame(renderImageHighlights);
                        };
                        wrapper.appendChild(img);
                        viewer.appendChild(_buildZoomToolbar(function (z) {
                            wrapper.style.transformOrigin = 'top left';
                            wrapper.style.transform = 'scale(' + z + ')';
                        }));
                        var scrollArea = document.createElement('div');
                        scrollArea.className = 'copilot-pdf-scroll-area';
                        scrollArea.appendChild(wrapper);
                        viewer.appendChild(scrollArea);
                    });
                }
                return resp.arrayBuffer().then(function (buf) {
                    renderPdfWithHighlights(viewer, buf, docId, docName, viewerBboxes);
                });
            })
            .catch(function () {
                viewer.innerHTML = '<div class="copilot-pdf-loading">Failed to load document.</div>';
            });
    }

    function hidePdfViewer() {
        var viewer = document.getElementById('copilot-pdf-viewer');
        if (viewer) { viewer.style.display = 'none'; viewer.innerHTML = ''; }
        if (pdfModal) { pdfModal.style.display = 'none'; }
        pdfViewerActive = false;
    }

    function renderPdfWithHighlights(container, pdfData, docId, docName, bboxes) {
        bboxes = bboxes || [];
        var targetPage = bboxes.length > 0 ? _normalizePageIndex(bboxes[0].page) : 0;

        // Load pdf.js from local vendor files if not already loaded
        var pdfjsLib = window.pdfjsLib;
        if (pdfjsLib) {
            _renderPage(pdfjsLib, container, pdfData, targetPage, bboxes, docName);
            return;
        }

        var moduleBase = webRoot + '/interface/modules/custom_modules/oe-module-clinical-copilot/public/js/pdfjs';
        var script = document.createElement('script');
        script.src = moduleBase + '/pdf.min.js';
        script.onload = function () {
            var lib = window.pdfjsLib;
            if (lib) {
                lib.GlobalWorkerOptions.workerSrc = moduleBase + '/pdf.worker.min.js';
                _renderPage(lib, container, pdfData, targetPage, bboxes, docName);
            } else {
                container.innerHTML = '<div class="copilot-pdf-loading">Failed to load PDF viewer.</div>';
            }
        };
        script.onerror = function () {
            container.innerHTML = '<div class="copilot-pdf-loading">Failed to load PDF viewer library.</div>';
        };
        document.head.appendChild(script);
    }

    function _buildZoomToolbar(onZoomChange) {
        var zoomLevel = 1.0;
        var toolbar = document.createElement('div');
        toolbar.className = 'copilot-pdf-zoom-toolbar';

        var outBtn = document.createElement('button');
        outBtn.type = 'button';
        outBtn.className = 'copilot-pdf-zoom-btn';
        outBtn.innerHTML = '&#x1F50D;&#x2212;';
        outBtn.title = 'Zoom out';

        var label = document.createElement('span');
        label.className = 'copilot-pdf-zoom-label';
        label.textContent = '100%';

        var inBtn = document.createElement('button');
        inBtn.type = 'button';
        inBtn.className = 'copilot-pdf-zoom-btn';
        inBtn.innerHTML = '&#x1F50D;&#x2B;';
        inBtn.title = 'Zoom in';

        outBtn.addEventListener('click', function () {
            if (zoomLevel > 0.5) {
                zoomLevel = Math.round((zoomLevel - 0.25) * 100) / 100;
                label.textContent = Math.round(zoomLevel * 100) + '%';
                onZoomChange(zoomLevel);
            }
        });
        inBtn.addEventListener('click', function () {
            if (zoomLevel < 3.0) {
                zoomLevel = Math.round((zoomLevel + 0.25) * 100) / 100;
                label.textContent = Math.round(zoomLevel * 100) + '%';
                onZoomChange(zoomLevel);
            }
        });

        toolbar.appendChild(outBtn);
        toolbar.appendChild(label);
        toolbar.appendChild(inBtn);
        return toolbar;
    }

    function _renderPage(pdfjsLib, container, pdfData, pageIndex, bboxes, docName) {
        pdfjsLib.getDocument({ data: pdfData }).promise.then(function (pdf) {
            return pdf.getPage(pageIndex + 1);
        }).then(function (page) {
            container.innerHTML = '';

            var title = document.createElement('div');
            title.className = 'copilot-pdf-title';
            title.textContent = docName || 'Document';
            container.appendChild(title);

            var wrapper = document.createElement('div');
            wrapper.className = 'copilot-pdf-page-wrapper';

            var scrollArea = document.createElement('div');
            scrollArea.className = 'copilot-pdf-scroll-area';
            scrollArea.appendChild(wrapper);

            // Append the toolbar and scroll-area BEFORE measuring so the
            // flex layout has resolved real client dimensions on
            // scrollArea (which is now the actual scrolling viewport,
            // independent of the title/toolbar that sit above it).
            container.appendChild(_buildZoomToolbar(function (z) { renderAtZoom(z); }));
            container.appendChild(scrollArea);

            var baseViewport = page.getViewport({ scale: 1.0 });
            // Fit the PDF page to the scroll viewport's content width at
            // zoom 1.0, with a small breathing margin (so the page never
            // overflows horizontally at base zoom).
            var fitWidth = Math.max(1, scrollArea.clientWidth - 8);
            var baseScale = fitWidth / baseViewport.width;

            // First bbox on this page drives zoom/scroll — skip oversize
            // extraction boxes so we do not zoom/scroll to a region we
            // deliberately refuse to highlight.
            var approxViewportW = baseViewport.width * baseScale;
            var approxViewportH = baseViewport.height * baseScale;
            var focusBbox = null;
            for (var fi = 0; fi < bboxes.length; fi++) {
                var cand = bboxes[fi];
                if (_normalizePageIndex(cand.page) === pageIndex
                    && cand.page_width && cand.page_height
                    && !_shouldSkipCopilotPdfHighlight(cand, approxViewportW, approxViewportH)) {
                    focusBbox = cand;
                    break;
                }
            }

            // Pick a gentle initial zoom that makes a small highlight
            // readable without blowing up an already-large highlight.
            // Strategy:
            //   * Start at 1.0 (page-fits-width).
            //   * If the highlight at zoom 1 is small enough that we can
            //     comfortably enlarge it without overflowing the
            //     viewport, pick the LARGEST zoom that keeps the entire
            //     highlight visible with breathing room.
            //   * If the highlight is already big at zoom 1, leave zoom
            //     alone — the user can still pan/scroll, and the manual
            //     "+" button is right there.
            //   * Cap at 2.0 (gentler than earlier 3.0) — magnifying past
            //     2x routinely caused horizontal overflow that felt
            //     awkward even with horizontal scroll working.
            var initialZoom = 1.0;
            if (focusBbox) {
                var rawWidth = focusBbox.x1 - focusBbox.x0;
                var rawHeight = focusBbox.y1 - focusBbox.y0;
                var hScreenW = rawWidth
                    * ((baseViewport.width * baseScale) / focusBbox.page_width);
                var hScreenH = rawHeight
                    * ((baseViewport.height * baseScale) / focusBbox.page_height);
                var viewW = scrollArea.clientWidth || fitWidth;
                var viewH = scrollArea.clientHeight || 400;

                if (hScreenW > 0 && hScreenH > 0 && viewW > 0 && viewH > 0) {
                    var MARGIN = 0.80;
                    var MAX_AUTO_ZOOM = 2.0;
                    var fitZoom = Math.min(
                        (viewW * MARGIN) / hScreenW,
                        (viewH * MARGIN) / hScreenH
                    );
                    initialZoom = Math.max(1.0, Math.min(MAX_AUTO_ZOOM, fitZoom));
                }
            }

            function renderAtZoom(zoomLevel) {
                wrapper.innerHTML = '';
                var scale = baseScale * zoomLevel;
                var scaledViewport = page.getViewport({ scale: scale });

                var offscreen = document.createElement('canvas');
                offscreen.width = scaledViewport.width;
                offscreen.height = scaledViewport.height;
                var offCtx = offscreen.getContext('2d');
                offCtx.fillStyle = '#ffffff';
                offCtx.fillRect(0, 0, offscreen.width, offscreen.height);

                page.render({
                    canvasContext: offCtx,
                    viewport: scaledViewport
                }).promise.then(function () {
                    var img = document.createElement('img');
                    img.className = 'copilot-pdf-canvas';
                    img.src = offscreen.toDataURL('image/png');
                    img.width = scaledViewport.width;
                    img.height = scaledViewport.height;
                    wrapper.appendChild(img);

                    var pageBboxes = bboxes.filter(function (b) {
                        return _normalizePageIndex(b.page) === pageIndex;
                    });
                    for (var i = 0; i < pageBboxes.length; i++) {
                        var b = pageBboxes[i];
                        if (!b.page_width || !b.page_height) { continue; }
                        if (_shouldSkipCopilotPdfHighlight(b, scaledViewport.width, scaledViewport.height)) {
                            continue;
                        }
                        var highlight = document.createElement('div');
                        highlight.className = 'copilot-pdf-highlight';
                        var sx = scaledViewport.width / b.page_width;
                        var sy = scaledViewport.height / b.page_height;
                        highlight.style.left = (b.x0 * sx) + 'px';
                        highlight.style.top = (b.y0 * sy) + 'px';
                        highlight.style.width = ((b.x1 - b.x0) * sx) + 'px';
                        highlight.style.height = ((b.y1 - b.y0) * sy) + 'px';
                        wrapper.appendChild(highlight);
                    }

                    // Center the focused highlight inside the scroll
                    // viewport in both axes. scrollArea is the real
                    // scroller (overflow: auto) so this just works for
                    // both vertical and horizontal panning when the
                    // zoomed page is wider/taller than the viewport.
                    if (focusBbox) {
                        var fsx = scaledViewport.width / focusBbox.page_width;
                        var fsy = scaledViewport.height / focusBbox.page_height;
                        var hLeft = focusBbox.x0 * fsx;
                        var hTop = focusBbox.y0 * fsy;
                        var hWidth = (focusBbox.x1 - focusBbox.x0) * fsx;
                        var hHeight = (focusBbox.y1 - focusBbox.y0) * fsy;
                        var areaW = scrollArea.clientWidth || 0;
                        var areaH = scrollArea.clientHeight || 0;
                        scrollArea.scrollLeft = Math.max(
                            0, hLeft + hWidth / 2 - areaW / 2
                        );
                        scrollArea.scrollTop = Math.max(
                            0, hTop + hHeight / 2 - areaH / 2
                        );
                    }
                });
            }

            renderAtZoom(initialZoom);
        }).catch(function () {
            container.innerHTML = '<div class="copilot-pdf-loading">Failed to render PDF page.</div>';
        });
    }

    var _uploadAccept = '.pdf,.jpg,.jpeg,.png,.gif,.webp,.tiff,.bmp';
    var _docHeaderHtml = '<div class="copilot-doc-header">' +
        '<h3>Patient Documents</h3>' +
        '<div class="copilot-doc-header-actions">' +
        '<button type="button" class="copilot-doc-upload-btn" id="copilot-upload-lab" title="Upload Lab Report">&#x2B; Lab</button>' +
        '<button type="button" class="copilot-doc-upload-btn" id="copilot-upload-intake" title="Upload Intake Form">&#x2B; Intake</button>' +
        '<button type="button" class="copilot-doc-refresh" id="copilot-doc-refresh" title="Refresh documents">&#x21BB;</button>' +
        '</div></div>' +
        '<input type="file" id="copilot-doc-file-input" accept="' + _uploadAccept + '" style="display:none">';

    var _pendingUploadCategory = '';
    var _extractionInFlight = false;
    var _lastAutoExtractionAt = 0;

    function _attachDocHeaderHandlers() {
        var refreshBtn = document.getElementById('copilot-doc-refresh');
        if (refreshBtn) { refreshBtn.addEventListener('click', function () { fetchDocuments(); }); }

        var labBtn = document.getElementById('copilot-upload-lab');
        if (labBtn) { labBtn.addEventListener('click', function () { _startUpload('Lab Report'); }); }

        var intakeBtn = document.getElementById('copilot-upload-intake');
        if (intakeBtn) { intakeBtn.addEventListener('click', function () { _startUpload('Patient Information'); }); }

        var fileInput = document.getElementById('copilot-doc-file-input');
        if (fileInput) { fileInput.addEventListener('change', _handleFileSelected); }
    }

    function _startUpload(category) {
        _pendingUploadCategory = category;
        var fileInput = document.getElementById('copilot-doc-file-input');
        if (fileInput) {
            fileInput.value = '';
            fileInput.click();
        }
    }

    function _buildUploadProgressHtml(step, label, error) {
        var pct = error ? 0 : Math.round((step / 3) * 100);
        var barClass = error ? 'copilot-upload-bar-error' : '';
        return '<div class="copilot-doc-upload-status' + (error ? ' copilot-doc-upload-error' : '') + '">' +
            '<div class="copilot-upload-steps">' +
            '<span class="copilot-upload-step' + (step >= 1 ? ' active' : '') + '">1. Upload</span>' +
            '<span class="copilot-upload-step-sep">\u203A</span>' +
            '<span class="copilot-upload-step' + (step >= 2 ? ' active' : '') + '">2. Extract</span>' +
            '<span class="copilot-upload-step-sep">\u203A</span>' +
            '<span class="copilot-upload-step' + (step >= 3 ? ' active' : '') + '">3. Save</span>' +
            '</div>' +
            '<div class="copilot-upload-bar-track"><div class="copilot-upload-bar-fill ' + barClass + '" style="width:' + pct + '%"></div></div>' +
            '<div class="copilot-upload-label">' + escapeHtml(label) + '</div>' +
            '</div>';
    }

    function _setUploadProgress(step, label, error) {
        var el = docsPanel && docsPanel.querySelector('.copilot-doc-upload-status');
        if (el) {
            el.outerHTML = _buildUploadProgressHtml(step, label, error);
        }
    }

    async function _handleFileSelected(e) {
        var file = e.target.files && e.target.files[0];
        if (!file || !_pendingUploadCategory) { return; }

        var category = _pendingUploadCategory;
        _pendingUploadCategory = '';

        // Insert progress widget after header
        if (docsPanel) {
            var header = docsPanel.querySelector('.copilot-doc-header');
            if (header) {
                var tmp = document.createElement('div');
                tmp.innerHTML = _buildUploadProgressHtml(1, 'Uploading ' + file.name + '\u2026', false);
                header.after(tmp.firstChild);
            }
        }

        try {
            var base64 = await _fileToBase64(file);

            var apiCsrf = getApiCsrfToken();
            if (!apiCsrf) {
                _setUploadProgress(1, 'Upload failed: no CSRF token.', true);
                return;
            }

            if (typeof top !== 'undefined' && typeof top.restoreSession === 'function') {
                top.restoreSession();
            }

            var response = await fetch(resolveApiBaseUrl() + '/apis/default/api/copilot/documents/upload', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', APICSRFTOKEN: apiCsrf },
                body: JSON.stringify({
                    file: base64,
                    filename: file.name,
                    category: category,
                    mimetype: file.type || 'application/pdf'
                })
            });

            var payload = await response.json().catch(function () { return {}; });
            var data = unwrapApiPayload(payload);

            if (!response.ok || (data && data.error)) {
                _setUploadProgress(1, 'Upload failed: ' + ((data && data.error) || 'Unknown error'), true);
                return;
            }

            // Step 2: Extracting
            _setUploadProgress(2, 'Extracting data from ' + file.name + '\u2026', false);

            await triggerExtraction();

            // Step 3: Saving / refreshing
            _setUploadProgress(3, 'Done! Refreshing\u2026', false);

            fetchDocuments();
        } catch (err) {
            _setUploadProgress(1, 'Upload failed: ' + err.message, true);
        }
    }

    function _fileToBase64(file) {
        return new Promise(function (resolve, reject) {
            var reader = new FileReader();
            reader.onload = function () {
                // Strip the data:...;base64, prefix
                var result = reader.result;
                var idx = result.indexOf(',');
                resolve(idx >= 0 ? result.substring(idx + 1) : result);
            };
            reader.onerror = function () { reject(new Error('Failed to read file.')); };
            reader.readAsDataURL(file);
        });
    }

    function _fetchWithTimeout(url, options, timeoutMs) {
        timeoutMs = timeoutMs || 12000;
        if (typeof AbortController === 'undefined') {
            return fetch(url, options);
        }
        var controller = new AbortController();
        var timer = setTimeout(function () { controller.abort(); }, timeoutMs);
        var opts = options || {};
        opts.signal = controller.signal;
        return fetch(url, opts).finally(function () {
            clearTimeout(timer);
        });
    }

    async function fetchDocuments() {
        if (!docsPanel) { return; }
        docsPanel.innerHTML = '<div class="copilot-doc-loading">Loading documents...</div>';

        var apiCsrf = getApiCsrfToken();
        if (!apiCsrf) {
            docsPanel.innerHTML = _docHeaderHtml + '<div class="copilot-doc-empty">Unable to load documents (no CSRF token).</div>';
            _attachDocHeaderHandlers();
            return;
        }

        try {
            if (typeof top !== 'undefined' && typeof top.restoreSession === 'function') {
                top.restoreSession();
            }
            var url = resolveApiBaseUrl() + '/apis/default/api/copilot/documents';
            var response = await _fetchWithTimeout(url, {
                method: 'GET',
                credentials: 'same-origin',
                headers: { APICSRFTOKEN: apiCsrf }
            }, 20000);
            var payload = await response.json().catch(function () { return {}; });
            var docs = unwrapApiPayload(payload);

            if (!response.ok || !Array.isArray(docs) || docs.length === 0) {
                docsPanel.innerHTML = _docHeaderHtml + '<div class="copilot-doc-empty">No documents found for this patient.</div>';
                _attachDocHeaderHandlers();
                await renderExtractionDebugAfterPanel();
                return;
            }

            fetchDocuments._retried = false;
            seedKnownDocs(docs);
            renderDocumentsList(docs);
            maybeAutoTriggerExtraction(docs);
            await renderExtractionDebugAfterPanel();
        } catch (e) {
            // Auto-retry once on timeout (cold-start or extraction blocking workers)
            if (e && e.name === 'AbortError' && !fetchDocuments._retried) {
                fetchDocuments._retried = true;
                setTimeout(function () { fetchDocuments(); }, 3000);
                return;
            }
            fetchDocuments._retried = false;
            var timeoutMsg = (e && e.name === 'AbortError')
                ? 'Timed out loading documents. Please try again.'
                : 'Error loading documents.';
            docsPanel.innerHTML = _docHeaderHtml + '<div class="copilot-doc-empty">' + timeoutMsg + '</div>';
            _attachDocHeaderHandlers();
            await renderExtractionDebugAfterPanel();
        }
    }

    function maybeAutoTriggerExtraction(docs) {
        if (!Array.isArray(docs) || docs.length === 0) { return; }
        var hasPending = docs.some(function (d) { return d && !d.extracted; });
        if (!hasPending || _extractionInFlight) { return; }
        var now = Date.now();
        // Avoid rapid retrigger loops when the backend is unavailable.
        if (now - _lastAutoExtractionAt < 10000) { return; }
        _lastAutoExtractionAt = now;
        triggerExtraction();
    }

    function renderDocumentsList(docs) {
        if (!docsPanel) { return; }
        var html = _docHeaderHtml;
        docs.forEach(function (doc) {
            var icon = doc.mimetype === 'application/pdf' ? '&#x1F4C4;'
                : (doc.mimetype && doc.mimetype.indexOf('image/') === 0 ? '&#x1F5BC;' : '&#x1F4CE;');
            var dateStr = doc.date ? new Date(doc.date).toLocaleDateString() : '';
            var sizeStr = doc.size ? formatFileSize(doc.size) : '';
            var meta = [dateStr, doc.category, sizeStr].filter(Boolean).join(' \u00B7 ');
            var statusHtml = doc.extracted
                ? '<span class="copilot-doc-status copilot-doc-extracted" title="Extracted">&#x2713;</span>'
                : '';
            var progressHtml = !doc.extracted
                ? '<div class="copilot-doc-progress" id="copilot-doc-progress-' + doc.id + '">' +
                  '<div class="copilot-doc-progress-bar"><div class="copilot-doc-progress-fill"></div></div>' +
                  '<span class="copilot-doc-progress-label">Waiting to extract\u2026</span></div>'
                : '';
            html += '<div class="copilot-doc-item" data-doc-id="' + doc.id + '">' +
                '<span class="copilot-doc-icon">' + icon + '</span>' +
                '<div class="copilot-doc-info">' +
                '<div class="copilot-doc-name">' + escapeHtml(doc.name || 'Untitled') + statusHtml + '</div>' +
                '<div class="copilot-doc-meta">' + escapeHtml(meta) + '</div>' +
                progressHtml +
                '<div class="copilot-doc-debug-slot" id="copilot-doc-debug-' + doc.id + '"></div>' +
                '</div>' +
                '<button type="button" class="copilot-doc-delete" data-doc-id="' + doc.id + '" title="Delete document and extracted data">&times;</button>' +
                '</div>';
        });
        docsPanel.innerHTML = html;
        _attachDocHeaderHandlers();
        // Attach delete handlers via event delegation
        docsPanel.querySelectorAll('.copilot-doc-delete').forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.stopPropagation();
                var docId = btn.getAttribute('data-doc-id');
                if (docId) { deleteDocument(parseInt(docId, 10)); }
            });
        });
        // Extraction debug is appended by renderExtractionDebugAfterPanel(), called from fetchDocuments()
    }

    /**
     * Render extraction debug section after the panel HTML is stable.
     * Uses cached state if available; otherwise fetches from the API.
     * Must be called after docsPanel.innerHTML has been set.
     */
    async function renderExtractionDebugAfterPanel() {
        if (!docsPanel) { return; }
        // Always fetch fresh extraction data from the DB so it shows
        // regardless of whether a chat question was asked this session.
        await fetchExtractionDebug();
    }

    function formatFileSize(bytes) {
        if (bytes < 1024) { return bytes + ' B'; }
        if (bytes < 1048576) { return Math.round(bytes / 1024) + ' KB'; }
        return (bytes / 1048576).toFixed(1) + ' MB';
    }

    function escapeHtml(str) {
        var div = document.createElement('div');
        div.appendChild(document.createTextNode(str));
        return div.innerHTML;
    }

    async function fetchExtractionDebug() {
        var apiCsrf = getApiCsrfToken();
        if (!apiCsrf) { return; }
        try {
            if (typeof top !== 'undefined' && typeof top.restoreSession === 'function') {
                top.restoreSession();
            }
            var response = await fetch(resolveApiBaseUrl() + '/apis/default/api/copilot/extracted-data', {
                method: 'GET',
                credentials: 'same-origin',
                headers: { APICSRFTOKEN: apiCsrf }
            });
            var payload = await response.json().catch(function () { return {}; });
            var data = unwrapApiPayload(payload);
            if (!response.ok || !data) { return; }

            var hasLabs = Array.isArray(data.lab_results) && data.lab_results.length > 0;
            var hasIntake = Array.isArray(data.intake_data) && data.intake_data.length > 0;
            var hasRaw = Array.isArray(data.raw_extractions) && data.raw_extractions.length > 0;
            if (!hasLabs && !hasIntake && !hasRaw) { return; }

            // Persist in state so it survives panel rebuilds, then render
            state.lastExtractionDebug = data;
            renderExtractionDebugSection(data);
        } catch (e) {
            // Non-critical — silently skip
        }
    }

    /**
     * Build the friendly "Imported Fields" view for an intake form document.
     * Reads directly from extracted_data (the full structured extraction) rather
     * than the subset persisted to lists/procedure_result tables.
     *
     * @param {Object} ed - The extracted_data object from a raw_extraction record.
     * @returns {HTMLElement|null}
     */
    function _buildIntakeFieldsView(ed) {
        var container = document.createElement('div');
        container.className = 'copilot-doc-fields-intake';

        function makeTypeLabel(text) {
            var el = document.createElement('div');
            el.className = 'copilot-doc-fields-type-label';
            el.textContent = text;
            return el;
        }

        function makeList(items) {
            var ul = document.createElement('ul');
            ul.className = 'copilot-doc-fields-list';
            items.forEach(function (text) {
                var li = document.createElement('li');
                li.textContent = text;
                ul.appendChild(li);
            });
            return ul;
        }

        function makeTable(headers, rows) {
            var tbl = document.createElement('table');
            tbl.className = 'copilot-doc-fields-table';
            var thead = document.createElement('thead');
            thead.innerHTML = '<tr>' + headers.map(function (h) { return '<th>' + escapeHtml(h) + '</th>'; }).join('') + '</tr>';
            tbl.appendChild(thead);
            var tbody = document.createElement('tbody');
            rows.forEach(function (cells) {
                var tr = document.createElement('tr');
                cells.forEach(function (cell, i) {
                    var td = document.createElement('td');
                    if (i === cells.length - 1) { td.className = 'copilot-doc-fields-range'; }
                    td.textContent = cell || '\u2014';
                    tr.appendChild(td);
                });
                tbody.appendChild(tr);
            });
            tbl.appendChild(tbody);
            return tbl;
        }

        // Chief concern
        if (ed.chief_concern) {
            container.appendChild(makeTypeLabel('Chief Concern'));
            var cc = document.createElement('p');
            cc.className = 'copilot-doc-fields-cc';
            cc.textContent = ed.chief_concern;
            container.appendChild(cc);
        }

        // Current medications
        var meds = ed.current_medications;
        if (Array.isArray(meds) && meds.length > 0) {
            container.appendChild(makeTypeLabel('Medications'));
            container.appendChild(makeTable(
                ['Medication', 'Dose \u00B7 Freq', 'Reason'],
                meds.map(function (m) {
                    return [
                        m.name,
                        [m.dose, m.frequency].filter(Boolean).join(' \u00B7 '),
                        m.reason
                    ];
                })
            ));
        }

        // Allergies
        var allergies = ed.allergies;
        if (Array.isArray(allergies) && allergies.length > 0) {
            container.appendChild(makeTypeLabel('Allergies'));
            container.appendChild(makeTable(
                ['Substance', 'Reaction', 'Severity'],
                allergies.map(function (a) { return [a.substance, a.reaction, a.severity]; })
            ));
        }

        // Active problems
        var problems = ed.active_problems;
        if (Array.isArray(problems) && problems.length > 0) {
            container.appendChild(makeTypeLabel('Active Problems'));
            container.appendChild(makeList(problems.map(function (p) {
                return p.condition + (p.icd10 ? ' (' + p.icd10 + ')' : '');
            })));
        }

        // Family history
        var famHx = ed.family_history;
        if (Array.isArray(famHx) && famHx.length > 0) {
            container.appendChild(makeTypeLabel('Family History'));
            container.appendChild(makeList(famHx.map(function (f) {
                return (f.relation ? f.relation + ': ' : '') + (f.condition || '\u2014');
            })));
        }

        // Surgical history
        var surgHx = ed.surgical_history;
        if (Array.isArray(surgHx) && surgHx.length > 0) {
            container.appendChild(makeTypeLabel('Surgical History'));
            container.appendChild(makeList(surgHx.map(function (s) {
                return typeof s === 'string' ? s : (s.procedure || JSON.stringify(s));
            })));
        }

        // Social history \u2014 show the clinically relevant fields, skip "None" entries
        var sh = ed.social_history;
        if (sh && typeof sh === 'object') {
            var shItems = [];
            if (sh.tobacco) { shItems.push('Tobacco: ' + sh.tobacco); }
            if (sh.alcohol) { shItems.push('Alcohol: ' + sh.alcohol); }
            if (sh.exercise) { shItems.push('Exercise: ' + sh.exercise); }
            if (sh.occupation) { shItems.push('Occupation: ' + sh.occupation); }
            if (sh.recreational_drugs && sh.recreational_drugs.toLowerCase() !== 'none') {
                shItems.push('Recreational drugs: ' + sh.recreational_drugs);
            }
            if (shItems.length > 0) {
                container.appendChild(makeTypeLabel('Social History'));
                container.appendChild(makeList(shItems));
            }
        }

        return container.childNodes.length > 0 ? container : null;
    }

    function renderExtractionDebugSection(data) {
        if (!docsPanel) { return; }

        // Group raw_extractions by document_id for per-document rendering
        var byDocId = {};
        if (Array.isArray(data.raw_extractions)) {
            data.raw_extractions.forEach(function (ext) {
                var docId = ext.document_id;
                if (!byDocId[docId]) { byDocId[docId] = []; }
                byDocId[docId].push(ext);
            });
        }

        // Group lab_results by document_id
        var labsByDocId = {};
        if (Array.isArray(data.lab_results)) {
            data.lab_results.forEach(function (lab) {
                var docId = lab.document_id;
                if (!docId) { return; }
                if (!labsByDocId[docId]) { labsByDocId[docId] = []; }
                labsByDocId[docId].push(lab);
            });
        }

        // Group intake_data by document_id \u2014 used as a fallback when no raw_extractions
        // exist for a document (e.g. older extractions).
        var intakeByDocId = {};
        if (Array.isArray(data.intake_data)) {
            data.intake_data.forEach(function (item) {
                var match = (item.comments || '').match(/\[copilot:extracted:doc_id:(\d+)\]/);
                var docId = match ? match[1] : null;
                if (!docId && item.source_citation && item.source_citation.doc_id) {
                    docId = String(item.source_citation.doc_id);
                }
                if (!docId) { return; }
                if (!intakeByDocId[docId]) { intakeByDocId[docId] = []; }
                intakeByDocId[docId].push(item);
            });
        }

        // Collect all document IDs that have any data
        var allDocIds = {};
        Object.keys(byDocId).forEach(function (id) { allDocIds[id] = true; });
        Object.keys(labsByDocId).forEach(function (id) { allDocIds[id] = true; });
        Object.keys(intakeByDocId).forEach(function (id) { allDocIds[id] = true; });

        Object.keys(allDocIds).forEach(function (docId) {
            var slot = document.getElementById('copilot-doc-debug-' + docId);
            if (!slot) { return; }
            slot.innerHTML = '';

            var labs = labsByDocId[docId] || [];
            var intakeFallback = intakeByDocId[docId] || [];
            var raw = byDocId[docId] || [];

            // Prefer the full structured extraction from raw_extractions for intake forms.
            var intakeRaw = raw.filter(function (r) { return r.doc_type === 'intake_form' && r.extracted_data; });
            var extractedData = intakeRaw.length > 0 ? intakeRaw[0].extracted_data : null;

            // \u2500\u2500 Friendly "Imported Fields" collapsible \u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500
            var hasFriendly = labs.length > 0 || extractedData !== null || intakeFallback.length > 0;
            if (hasFriendly) {
                var summaryParts = [];

                if (labs.length > 0) {
                    summaryParts.push(labs.length + ' lab result' + (labs.length !== 1 ? 's' : ''));
                }

                if (extractedData) {
                    var meds = extractedData.current_medications;
                    if (Array.isArray(meds) && meds.length > 0) {
                        summaryParts.push(meds.length + ' medication' + (meds.length !== 1 ? 's' : ''));
                    }
                    var allergies = extractedData.allergies;
                    if (Array.isArray(allergies) && allergies.length > 0) {
                        summaryParts.push(allergies.length + (allergies.length !== 1 ? ' allergies' : ' allergy'));
                    }
                    var problems = extractedData.active_problems;
                    if (Array.isArray(problems) && problems.length > 0) {
                        summaryParts.push(problems.length + ' problem' + (problems.length !== 1 ? 's' : ''));
                    }
                    if (Array.isArray(extractedData.family_history) && extractedData.family_history.length > 0) {
                        summaryParts.push('family hx');
                    }
                    if (extractedData.social_history && typeof extractedData.social_history === 'object') {
                        summaryParts.push('social hx');
                    }
                } else if (intakeFallback.length > 0) {
                    summaryParts.push(intakeFallback.length + ' intake item' + (intakeFallback.length !== 1 ? 's' : ''));
                }

                if (summaryParts.length === 0) { summaryParts.push('fields imported'); }

                var fieldsWrapper = document.createElement('div');
                fieldsWrapper.className = 'copilot-doc-fields';

                var fieldsToggle = document.createElement('button');
                fieldsToggle.type = 'button';
                fieldsToggle.className = 'copilot-doc-fields-toggle';
                fieldsToggle.innerHTML =
                    '<span class="copilot-doc-fields-label">Imported: ' + escapeHtml(summaryParts.join(' \u00B7 ')) + '</span>' +
                    '<span class="copilot-doc-fields-chevron">\u25BE</span>';
                fieldsWrapper.appendChild(fieldsToggle);

                var fieldsContent = document.createElement('div');
                fieldsContent.className = 'copilot-doc-fields-content';
                fieldsContent.style.display = 'none';

                // Lab results table
                if (labs.length > 0) {
                    var labTable = document.createElement('table');
                    labTable.className = 'copilot-doc-fields-table';
                    var thead = document.createElement('thead');
                    thead.innerHTML = '<tr><th>Test</th><th>Result</th><th>Ref range</th></tr>';
                    labTable.appendChild(thead);
                    var tbody = document.createElement('tbody');
                    labs.forEach(function (lab) {
                        var tr = document.createElement('tr');
                        var flagHtml = '';
                        var abn = (lab.abnormal || '').trim();
                        var abnL = abn.toLowerCase();
                        // Values that mean "within normal limits" — show no chip at all
                        var normalSet = { '': true, 'n': true, 'no': true, 'false': true, 'normal': true, 'wnl': true };
                        if (abn && !normalSet[abnL]) {
                            var isHigh = (abn === 'H' || abn === 'HH' || abnL === 'yes' || abnL === 'true' || abnL === 'high');
                            var isLow  = (abn === 'L' || abn === 'LL' || abnL === 'low');
                            var flagClass = isHigh ? 'copilot-doc-fields-flag-high'
                                          : isLow  ? 'copilot-doc-fields-flag-low'
                                          : 'copilot-doc-fields-flag-other';
                            // Normalise display text: boolean-style values → "A" (abnormal)
                            var flagText = (abnL === 'yes' || abnL === 'true') ? 'A' : abn.toUpperCase();
                            flagHtml = ' <span class="copilot-doc-fields-flag ' + flagClass + '">' + escapeHtml(flagText) + '</span>';
                        }
                        var valueStr = (lab.value !== null && lab.value !== undefined) ? escapeHtml(String(lab.value)) : '\u2014';
                        if (lab.units) {
                            valueStr += ' <span class="copilot-doc-fields-units">' + escapeHtml(lab.units) + '</span>';
                        }
                        tr.innerHTML =
                            '<td>' + escapeHtml(lab.test_name || '\u2014') + '</td>' +
                            '<td>' + valueStr + flagHtml + '</td>' +
                            '<td class="copilot-doc-fields-range">' + escapeHtml(lab.reference_range || '\u2014') + '</td>';
                        tbody.appendChild(tr);
                    });
                    labTable.appendChild(tbody);
                    fieldsContent.appendChild(labTable);
                }

                // Intake: rich view from raw_extractions, or simple fallback list
                if (extractedData) {
                    var intakeView = _buildIntakeFieldsView(extractedData);
                    if (intakeView) { fieldsContent.appendChild(intakeView); }
                } else if (intakeFallback.length > 0) {
                    var intakeByType = {};
                    intakeFallback.forEach(function (item) {
                        var t = item.type || 'Other';
                        if (!intakeByType[t]) { intakeByType[t] = []; }
                        intakeByType[t].push(item);
                    });
                    var intakeContainer = document.createElement('div');
                    intakeContainer.className = 'copilot-doc-fields-intake';
                    Object.keys(intakeByType).forEach(function (type) {
                        var typeLabel = document.createElement('div');
                        typeLabel.className = 'copilot-doc-fields-type-label';
                        typeLabel.textContent = type;
                        intakeContainer.appendChild(typeLabel);
                        var ul = document.createElement('ul');
                        ul.className = 'copilot-doc-fields-list';
                        intakeByType[type].forEach(function (item) {
                            var li = document.createElement('li');
                            var displayText = (item.title || item.comments || '\u2014')
                                .replace(/\s*\[copilot:extracted:doc_id:\d+\]/g, '').trim();
                            li.textContent = displayText;
                            ul.appendChild(li);
                        });
                        intakeContainer.appendChild(ul);
                    });
                    fieldsContent.appendChild(intakeContainer);
                }

                fieldsWrapper.appendChild(fieldsContent);

                fieldsToggle.addEventListener('click', function () {
                    var open = fieldsContent.style.display !== 'none';
                    fieldsContent.style.display = open ? 'none' : 'block';
                    fieldsToggle.querySelector('.copilot-doc-fields-chevron').textContent = open ? '\u25BE' : '\u25B4';
                });

                slot.appendChild(fieldsWrapper);
            }

            // \u2500\u2500 Dev JSON section (unchanged) \u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500
            if (raw.length === 0) { return; }

            var wrapper = document.createElement('div');
            wrapper.className = 'copilot-debug-section copilot-debug-extraction copilot-doc-debug-inline';

            var toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'copilot-debug-toggle';
            toggle.textContent = '\uD83E\uDDEA Raw Extracted Document Data';
            wrapper.appendChild(toggle);

            var pre = document.createElement('pre');
            pre.className = 'copilot-debug-pre';
            pre.style.display = 'none';
            pre.textContent = JSON.stringify(raw, null, 2);
            wrapper.appendChild(pre);

            var copyBtn = document.createElement('button');
            copyBtn.type = 'button';
            copyBtn.className = 'copilot-debug-copy';
            copyBtn.textContent = 'Copy JSON';
            copyBtn.style.display = 'none';
            wrapper.appendChild(copyBtn);

            toggle.addEventListener('click', function () {
                var open = pre.style.display !== 'none';
                pre.style.display = open ? 'none' : 'block';
                copyBtn.style.display = open ? 'none' : 'inline-block';
                toggle.textContent = open
                    ? '\uD83E\uDDEA Raw Extracted Document Data'
                    : '\uD83E\uDDEA Raw Extracted Document Data \u25B2';
            });

            copyBtn.addEventListener('click', function () {
                if (navigator.clipboard) {
                    navigator.clipboard.writeText(pre.textContent).then(function () {
                        copyBtn.textContent = 'Copied!';
                        setTimeout(function () { copyBtn.textContent = 'Copy JSON'; }, 2000);
                    });
                } else {
                    var ta = document.createElement('textarea');
                    ta.value = pre.textContent;
                    document.body.appendChild(ta);
                    ta.select();
                    document.execCommand('copy');
                    document.body.removeChild(ta);
                    copyBtn.textContent = 'Copied!';
                    setTimeout(function () { copyBtn.textContent = 'Copy JSON'; }, 2000);
                }
            });

            slot.appendChild(wrapper);
        });
    }

    async function triggerExtraction() {
        var apiCsrf = getApiCsrfToken();
        if (!apiCsrf) { return; }
        if (_extractionInFlight) { return; }
        _extractionInFlight = true;
        try {
            if (typeof top !== 'undefined' && typeof top.restoreSession === 'function') {
                top.restoreSession();
            }
            // Activate progress bars for all unextracted documents
            setExtractionProgressState('extracting');
            var response = await _fetchWithTimeout(resolveApiBaseUrl() + '/apis/default/api/copilot/extract-documents', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { APICSRFTOKEN: apiCsrf }
            }, 130000);
            var payload = await response.json().catch(function () { return {}; });
            var result = unwrapApiPayload(payload);
            if (!response.ok || (result && result.error)) {
                throw new Error((result && result.error) || 'Extraction failed');
            }
            // Mark all progress bars as complete
            setExtractionProgressState('done');
            // Fetch extraction debug whenever there is any extracted data on file —
            // either newly extracted this session or previously skipped (already done).
            // This pre-loads state.lastExtractionDebug so the Documents panel can render
            // it immediately on first open.
            if (result && (result.extracted > 0 || result.skipped > 0)) {
                await fetchExtractionDebug();
                // Re-fetch document list to update checkmarks and render per-doc debug
                if (docsPanelActive) {
                    fetchDocuments();
                }
            }
        } catch (e) {
            setExtractionProgressState('error');
        } finally {
            _extractionInFlight = false;
        }
    }

    /**
     * Update visual state of all document progress bars.
     * @param {'extracting'|'done'|'error'} progressState
     */
    function setExtractionProgressState(progressState) {
        var bars = (docsPanel || document).querySelectorAll('.copilot-doc-progress');
        for (var i = 0; i < bars.length; i++) {
            var bar = bars[i];
            var fill = bar.querySelector('.copilot-doc-progress-fill');
            var label = bar.querySelector('.copilot-doc-progress-label');
            if (progressState === 'extracting') {
                if (fill) { fill.classList.add('copilot-doc-progress-active'); }
                if (label) { label.textContent = 'Extracting\u2026'; }
            } else if (progressState === 'done') {
                if (fill) {
                    fill.classList.remove('copilot-doc-progress-active');
                    fill.style.width = '100%';
                }
                if (label) { label.textContent = 'Done'; }
                setTimeout(function () { bar.style.display = 'none'; }, 1200);
            } else if (progressState === 'error') {
                if (fill) { fill.classList.remove('copilot-doc-progress-active'); }
                if (label) { label.textContent = 'Extraction failed'; label.style.color = '#dc2626'; }
            }
        }
    }

    function showConfirmDialog(message, onConfirm) {
        var overlay   = document.getElementById('copilot-confirm-overlay');
        var msg       = document.getElementById('copilot-confirm-msg');
        var okBtn     = document.getElementById('copilot-confirm-ok');
        var cancelBtn = document.getElementById('copilot-confirm-cancel');
        if (!overlay) { return; }
        // Restore to confirm mode (Delete + Cancel)
        okBtn.textContent = 'Delete';
        okBtn.className = 'copilot-confirm-ok';
        cancelBtn.style.display = '';
        msg.textContent = message;
        overlay.style.display = 'flex';
        function cleanup() {
            overlay.style.display = 'none';
            okBtn.removeEventListener('click', handleOk);
            cancelBtn.removeEventListener('click', handleCancel);
        }
        function handleOk() { cleanup(); onConfirm(); }
        function handleCancel() { cleanup(); }
        okBtn.addEventListener('click', handleOk);
        cancelBtn.addEventListener('click', handleCancel);
    }

    function showAlertDialog(message) {
        var overlay   = document.getElementById('copilot-confirm-overlay');
        var msg       = document.getElementById('copilot-confirm-msg');
        var okBtn     = document.getElementById('copilot-confirm-ok');
        var cancelBtn = document.getElementById('copilot-confirm-cancel');
        if (!overlay) { return; }
        // Alert mode: only an OK button, no Cancel, neutral styling
        okBtn.textContent = 'OK';
        okBtn.className = 'copilot-confirm-cancel';
        cancelBtn.style.display = 'none';
        msg.textContent = message;
        overlay.style.display = 'flex';
        function cleanup() {
            overlay.style.display = 'none';
            okBtn.removeEventListener('click', cleanup);
        }
        okBtn.addEventListener('click', cleanup);
    }

    async function deleteDocument(docId) {
        showConfirmDialog(
            'Delete this document and all its extracted data (medications, allergies, labs, etc.)?',
            async function () {
                var apiCsrf = getApiCsrfToken();
                if (!apiCsrf) { return; }
                try {
                    if (typeof top !== 'undefined' && typeof top.restoreSession === 'function') {
                        top.restoreSession();
                    }
                    var response = await fetch(resolveApiBaseUrl() + '/apis/default/api/copilot/documents/' + docId, {
                        method: 'DELETE',
                        credentials: 'same-origin',
                        headers: { APICSRFTOKEN: apiCsrf }
                    });
                    if (response.ok) {
                        // Re-render the documents panel
                        fetchDocuments();
                    } else {
                        var payload = await response.json().catch(function () { return {}; });
                        var data = unwrapApiPayload(payload);
                        showAlertDialog('Failed to delete document: ' + ((data && data.error) || 'Unknown error'));
                    }
                } catch (e) {
                    showAlertDialog('Failed to delete document.');
                }
            }
        );
    }

    // ── Document upload watcher ──────────────────────────────────────────────
    // Polls for newly uploaded documents so extraction starts automatically
    // after a user uploads a Lab Report or Patient Information document,
    // without requiring a page reload or widget reinit.
    var _knownDocIds = {};        // { docId: true } — IDs we already know about
    var _docWatcherTimer = null;
    var DOC_WATCH_INTERVAL_MS = 15000; // 15 seconds

    function startDocumentWatcher() {
        stopDocumentWatcher();
        _docWatcherTimer = setInterval(checkForNewDocuments, DOC_WATCH_INTERVAL_MS);
    }

    function stopDocumentWatcher() {
        if (_docWatcherTimer) {
            clearInterval(_docWatcherTimer);
            _docWatcherTimer = null;
        }
    }

    /**
     * Seed the known-doc set from an array of doc objects (e.g. from fetchDocuments).
     */
    function seedKnownDocs(docs) {
        _knownDocIds = {};
        if (Array.isArray(docs)) {
            docs.forEach(function (d) { _knownDocIds[d.id] = true; });
        }
    }

    /**
     * Lightweight poll: fetch the document list and check for new unextracted docs.
     * If found, trigger extraction and refresh the UI.
     */
    async function checkForNewDocuments() {
        var apiCsrf = getApiCsrfToken();
        if (!apiCsrf) { return; }
        try {
            if (typeof top !== 'undefined' && typeof top.restoreSession === 'function') {
                top.restoreSession();
            }
            var response = await fetch(resolveApiBaseUrl() + '/apis/default/api/copilot/documents', {
                method: 'GET',
                credentials: 'same-origin',
                headers: { APICSRFTOKEN: apiCsrf }
            });
            var payload = await response.json().catch(function () { return {}; });
            var docs = unwrapApiPayload(payload);
            if (!response.ok || !Array.isArray(docs)) { return; }

            // Detect new unextracted documents
            var hasNewUnextracted = false;
            docs.forEach(function (doc) {
                if (!_knownDocIds[doc.id]) {
                    _knownDocIds[doc.id] = true;
                    if (!doc.extracted) {
                        hasNewUnextracted = true;
                    }
                }
            });

            if (hasNewUnextracted) {
                // New docs found — trigger extraction
                await triggerExtraction();
                // Refresh the documents panel if it's currently visible
                if (docsPanelActive) {
                    fetchDocuments();
                }
            }
        } catch (e) {
            // Non-critical — silently skip
        }
    }

    var backButton = document.getElementById('copilot-back');

    function showBackButton() {
        if (backButton) { backButton.style.display = ''; }
    }

    function hideBackButton() {
        if (backButton) { backButton.style.display = 'none'; }
    }

    if (docsButton) {
        docsButton.addEventListener('click', function () {
            if (docsPanelActive) {
                hideDocumentsPanel();
                hideBackButton();
            } else {
                showDocumentsPanel();
                showBackButton();
            }
        });
    }

    if (backButton) {
        backButton.addEventListener('click', function () {
            if (pdfViewerActive) {
                hidePdfViewer();
                if (!docsPanelActive) {
                    hideBackButton();
                }
                return;
            }
            if (docsPanelActive) {
                hideDocumentsPanel();
            }
            hideBackButton();
            // Reload current conversation to restore chat view
            restoreConversationId();
            loadHistoryIfAny();
        });
    }

    if (pdfModalClose) {
        pdfModalClose.addEventListener('click', function () {
            hidePdfViewer();
        });
    }

    if (pdfModal) {
        pdfModal.addEventListener('click', function (e) {
            if (e.target === pdfModal) {
                hidePdfViewer();
            }
        });
    }

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && pdfViewerActive) {
            hidePdfViewer();
        }
    });

    function renderShell() {
        root.innerHTML = [
            '<div class="copilot-resize-handle" id="copilot-resize-handle"></div>',
            '<div class="copilot-header">',
            '<div class="copilot-title">Clinical Co-Pilot</div>',
            '<div class="copilot-controls">',
            '<button id="copilot-back" type="button" class="copilot-control-btn" style="display:none;">Back to chat</button>',
            '<button id="copilot-new" type="button" class="copilot-control-btn">New conversation</button>',
            '<button id="copilot-history-btn" type="button" class="copilot-control-btn">History</button>',
            '<button id="copilot-docs-btn" type="button" class="copilot-control-btn">Documents</button>',
            '<button id="copilot-clear" type="button" class="copilot-control-btn">Clear view</button>',
            '<button id="copilot-retry" type="button" class="copilot-control-btn" disabled>Retry</button>',
            '</div>',
            '<button id="copilot-minimize" type="button" class="copilot-minimize-btn" title="Minimize">&#x2212;</button>',
            '</div>',
            '<div class="copilot-capability-banner">',
            '<span class="copilot-capability-tag copilot-capability-new">New</span> ',
            'Prognostic references &mdash; ask about survival rates, disease staging, and scoring tools (NYHA, Charlson, MELD&hellip;)',
            '</div>',
            '<div class="copilot-history" id="copilot-history"></div>',
            '<div class="copilot-documents-panel" id="copilot-documents-panel" style="display:none;"></div>',
            '<div class="copilot-doc-modal" id="copilot-doc-modal" style="display:none;">',
            '<div class="copilot-doc-modal-content">',
            '<button type="button" class="copilot-doc-modal-close" id="copilot-doc-modal-close" aria-label="Close document viewer">&times;</button>',
            '<div class="copilot-pdf-viewer" id="copilot-pdf-viewer" style="display:none;"></div>',
            '</div>',
            '</div>',
            '<div class="copilot-confirm-overlay" id="copilot-confirm-overlay" style="display:none;">',
            '<div class="copilot-confirm-dialog">',
            '<p class="copilot-confirm-msg" id="copilot-confirm-msg"></p>',
            '<div class="copilot-confirm-actions">',
            '<button type="button" class="copilot-confirm-cancel" id="copilot-confirm-cancel">Cancel</button>',
            '<button type="button" class="copilot-confirm-ok" id="copilot-confirm-ok">Delete</button>',
            '</div>',
            '</div>',
            '</div>',
            '<div class="copilot-composer">',
            '<textarea id="copilot-message" placeholder="Ask about this patient..."></textarea>',
            '<button id="copilot-send" type="button">Send</button>',
            '</div>',
            '<div class="copilot-suggestions" id="copilot-suggestions"></div>'
        ].join('');
    }

    function getApiCsrfToken() {
        var fromRoot = root.dataset.apiCsrf || '';
        if (fromRoot !== '') {
            return fromRoot;
        }
        if (typeof top !== 'undefined' && top.api_csrf_token_js) {
            return String(top.api_csrf_token_js);
        }
        return '';
    }

    function restoreConversationId() {
        try {
            var s = sessionStorage.getItem(conversationStorageKey);
            if (s && typeof s === 'string' && s.length >= 16) {
                state.conversationId = s;
            }
        } catch (ignore) {
        }
    }

    function persistConversationId() {
        if (!state.conversationId) {
            return;
        }
        try {
            sessionStorage.setItem(conversationStorageKey, state.conversationId);
        } catch (ignore) {
        }
    }

    function cacheBriefing(data) {
        try {
            sessionStorage.setItem(briefingCacheKey, JSON.stringify({
                content: data.content || '',
                citations: data.citations || [],
                verification: data.verification || null
            }));
        } catch (ignore) {
        }
    }

    function restoreCachedBriefing() {
        try {
            var raw = sessionStorage.getItem(briefingCacheKey);
            if (raw) {
                return JSON.parse(raw);
            }
        } catch (ignore) {
        }
        return null;
    }

    function clearTranscriptView() {
        if (!historyEl) {
            return;
        }
        historyEl.innerHTML = '';
    }

    // Matches section headers produced by ResponseFormatter::formatToolResult().
    // Vital Signs header is now "Vital Signs — N readings on file:" (longitudinal).
    // Preventive Care header is now "[Preventive Care Data — ...]" (structured facts).
    var sectionLabelPattern = /^(Patient:|Active Medications:|Problem List:|Allergies:|Recent Labs:|Vital Signs(?:\s*[—(][^:\n]*)?:|Recent Encounters:|Immunizations:|\[Preventive Care Data[^\]]*\]|Preventive Care(?:\s+(?:Gaps|Data))?:|FDA Drug Label \(openFDA\) · RxNorm \(RxNav\):|Drug Interaction Check(?:\s*\([^)]*\))?:|WARNING:)/;
    var patientLinePattern = /^Patient:\s/;
    var noneOnFilePattern = /None on file\.|No gaps identified\.|Rules not yet configured\.|Never recorded in any visit:|None documented in this system\./;

    // Map section labels to the tool that sources them
    var sectionToTool = {
        'Patient:': 'get_patient_demographics',
        'Active Medications:': 'get_active_medications',
        'Problem List:': 'get_problem_list',
        'Allergies:': 'get_allergies',
        'Recent Labs:': 'get_recent_labs',
        'Vital Signs': 'get_vital_signs',
        'Recent Encounters:': 'get_encounter_history',
        'Immunizations:': 'get_immunizations',
        'Preventive Care': 'get_preventive_care_gaps',
        '[Preventive Care Data': 'get_preventive_care_gaps',
        'FDA Drug Label (openFDA) · RxNorm (RxNav):': 'check_drug_interactions',
        'Drug Interaction Check:': 'check_drug_interactions',
        'WARNING:': 'check_drug_interactions'
    };

    function getToolDisplayName(toolName) {
        return toolDisplayNames[toolName] || toolName;
    }

    /**
     * Convert a sidecar source_id (corpus filename) into a human-readable label.
     * e.g. "ada_diabetes_standards_2024.txt" → "ADA Diabetes Standards 2024"
     *      "aha_acc_hypertension_2023.txt"    → "AHA/ACC Hypertension 2023"
     */
    function getGuidelineDisplayName(sourceId) {
        var knownNames = {
            'ada_diabetes_standards_2024.txt':  'ADA Diabetes Standards 2024',
            'aha_acc_hypertension_2023.txt':    'AHA/ACC Hypertension 2023',
            'uspstf_preventive_screening.txt':  'USPSTF Preventive Screening',
            'cdc_immunization_schedule_2024.txt': 'CDC Immunization Schedule 2024'
        };
        if (knownNames[sourceId]) { return knownNames[sourceId]; }
        // Generic fallback: strip extension, replace separators, title-case
        return sourceId
            .replace(/\.[^.]+$/, '')          // remove extension
            .replace(/[_-]/g, ' ')            // underscores/hyphens → spaces
            .replace(/\b\w/g, function(c) { return c.toUpperCase(); }); // title-case
    }

    /**
     * Convert a raw JSON snippet into readable key-value text.
     */
    function formatSnippet(raw) {
        if (!raw) { return ''; }
        // Try to parse as JSON and extract meaningful fields
        try {
            var trimmed = raw.replace(/^\.{3}/, '').replace(/\.{3}$/, '');
            var obj = JSON.parse(trimmed);
            if (obj && typeof obj === 'object') {
                return formatObject(obj);
            }
        } catch (e) {
            // Not valid JSON — try to clean up the raw string
        }
        // Fallback: strip JSON syntax for readability
        var cleaned = raw
            .replace(/[{}\[\]"]/g, '')
            .replace(/,/g, ', ')
            .replace(/:/g, ': ')
            .replace(/\s+/g, ' ')
            .trim()
            .substring(0, 300);
        // Normalize float-heavy DB strings in key/value snippets (e.g. "76.000000" -> "76").
        return cleaned.replace(/(:\s*)(-?\d+\.\d+)\b/g, function (_match, prefix, rawNumber) {
            if (_utils.formatVitalValue) {
                return prefix + _utils.formatVitalValue(rawNumber);
            }
            var n = parseFloat(rawNumber);
            if (isNaN(n)) { return prefix + rawNumber; }
            var s = n.toFixed(1);
            return prefix + (s.endsWith('.0') ? String(Math.round(n)) : s);
        });
    }

    function formatObject(obj) {
        var lines = [];
        var entries = obj.entries || obj;
        if (Array.isArray(entries)) {
            for (var i = 0; i < Math.min(entries.length, 5); i++) {
                lines.push(formatEntry(entries[i]));
            }
            if (entries.length > 5) { lines.push('... and ' + (entries.length - 5) + ' more'); }
        } else {
            lines.push(formatEntry(entries));
        }
        return lines.join('\n');
    }

    function formatEntry(entry) {
        if (typeof entry !== 'object' || entry === null) { return String(entry); }
        var parts = [];
        var skipKeys = {
            'id':1, 'uuid':1, 'pid':1, 'pubpid':1, 'puuid':1, 'user':1, 'groupname':1,
            'authorized':1, 'activity':1, 'modifydate':1, 'table':1, 'facility_id':1, 'external_id':1,
            'procedure_result_id':1, 'document_id':1, 'result_status':1, 'range_low':1, 'range_high':1,
            'date_report':1, 'result_code':1, 'coding':1, 'subtype':1, 'date_ordered':1, 'order_status':1,
            'procedure_order_id':1, 'procedure_report_id':1, 'report_status':1,
            'type':1, 'occurrence':1, 'classification':1, 'class':1, 'reinjury_id':1, 'erx_source':1,
            'uploaded':1, 'patient_id':1, 'referredby':1, 'extrainfo':1, 'reaction':1, 'verification':1,
            'outcome':1, 'destination':1, 'returndate':1,
            'ss':1, 'ad_reviewed':1, 'drivers_license':1, 'financial_review':1, 'billing_note':1,
            'ref_providerID':1, 'providerID':1, 'pharmacy_id':1, 'hipaa_mail':1, 'hipaa_voice':1,
            'hipaa_notice':1, 'hipaa_message':1, 'hipaa_allowsms':1, 'hipaa_allowemail':1,
            'regdate':1, 'pricelevel':1, 'care_team_status':1, 'imm_reg_status':1,
            'imm_reg_stat_effdate':1, 'publ_code_eff':1, 'protect_indicator':1, 'prot_indi_effdate':1,
            'guardiansname':1, 'allow_imm_reg_use':1, 'allow_imm_info_share':1,
            'allow_health_info_ex':1, 'allow_patient_portal':1, 'deceased_reason':1,
            'soap_import_status':1, 'cmsportal_login':1, 'title':1, 'mname':1, 'abook_type':1,
            'email_direct':1, 'dupscore':1, 'name_history':1, 'suffix':1, 'prefix':1,
            'publicity_code':1, 'imm_reg_stat_effdate':1
        };
        for (var key in entry) {
            if (!Object.prototype.hasOwnProperty.call(entry, key)) { continue; }
            if (skipKeys[key]) { continue; }
            var val = entry[key];
            if (val === null || val === '' || val === '0000-00-00' || val === '0000-00-00 00:00:00') { continue; }
            if (typeof val === 'object') { continue; }
            var label = key.replace(/_/g, ' ').replace(/\b\w/g, function(c){ return c.toUpperCase(); });
            var displayVal = (_utils.formatVitalValue && (typeof val === 'number' || (typeof val === 'string' && val !== '' && !isNaN(Number(val)))))
                ? _utils.formatVitalValue(val)
                : val;
            parts.push(label + ': ' + displayVal);
        }
        return parts.join(', ');
    }

    function findCitationForSection(sectionLabel, citations) {
        if (!Array.isArray(citations) || citations.length === 0) {
            return null;
        }
        // Find matching tool for this section label
        var toolName = null;
        for (var key in sectionToTool) {
            if (Object.prototype.hasOwnProperty.call(sectionToTool, key) && sectionLabel.indexOf(key) === 0) {
                toolName = sectionToTool[key];
                break;
            }
        }
        if (!toolName) {
            return null;
        }
        for (var i = 0; i < citations.length; i++) {
            if (citations[i] && citations[i].tool === toolName) {
                return citations[i];
            }
        }
        return null;
    }

    function createCitationMarker(citation) {
        var formatted = formatCitationDisplay(citation);

        var wrapper = document.createElement('span');
        wrapper.className = 'copilot-citation-wrapper';

        var sup = document.createElement('sup');
        sup.className = 'copilot-citation-marker';
        sup.textContent = '\u{1F4CE}';
        sup.title = formatted.label;

        var popup = document.createElement('div');
        popup.className = 'copilot-citation-popup';
        popup.style.display = 'none';

        var toolLabel = document.createElement('div');
        toolLabel.className = 'copilot-citation-tool';
        toolLabel.textContent = formatted.label;
        popup.appendChild(toolLabel);

        var snippetEl = document.createElement('div');
        snippetEl.className = 'copilot-citation-snippet';
        snippetEl.textContent = formatted.body;
        popup.appendChild(snippetEl);

        sup.addEventListener('click', function (e) {
            e.stopPropagation();
            var isVisible = popup.style.display !== 'none';
            popup.style.display = isVisible ? 'none' : 'block';
        });

        wrapper.appendChild(sup);
        wrapper.appendChild(popup);
        return wrapper;
    }

    function renderVerificationBadge(verification) {
        var badge = document.createElement('span');
        if (!verification || !verification.status) {
            return null;
        }
        var status = verification.status;
        if (status === 'passed') {
            badge.className = 'copilot-verify-badge copilot-verify-passed';
            badge.textContent = '\u2713 Verified';
            badge.title = 'All claims attributed to source data';
        } else if (status === 'partial') {
            badge.className = 'copilot-verify-badge copilot-verify-partial';
            badge.textContent = '\u26A0 Partial';
            badge.title = 'Some claims could not be verified against source data';
        } else if (status === 'failed') {
            badge.className = 'copilot-verify-badge copilot-verify-failed';
            badge.textContent = '\u2717 Failed';
            badge.title = 'Domain rule violation detected';
        } else {
            return null;
        }
        return badge;
    }

    /**
     * Process [UNVERIFIED: ...] markers in text, returning a document fragment
     * with unverified claims rendered in warning style.
     */
    function toTitleCaseLabel(label) {
        return label.replace(/\w\S*/g, function (word) {
            return word.charAt(0).toUpperCase() + word.slice(1).toLowerCase();
        });
    }

    function normalizeLegacySourceLabel(label) {
        var cleaned = String(label || '').trim();
        if (!cleaned) {
            return '';
        }

        var sourceAliases = {
            'encounter history': 'Encounter History',
            'patient record': 'Patient Record',
            'medication list': 'Medication List',
            'allergies': 'Allergies',
            'labs': 'Labs',
            'vitals': 'Vitals',
            'immunizations': 'Immunizations',
            'drug interactions': FDA_RXNORM_INTERACTION_SOURCE_LABEL,
            'drug interaction': FDA_RXNORM_INTERACTION_SOURCE_LABEL,
            'drug interaction check': FDA_RXNORM_INTERACTION_SOURCE_LABEL,
            'fda drug labels': FDA_RXNORM_INTERACTION_SOURCE_LABEL,
            'fda drug label': FDA_RXNORM_INTERACTION_SOURCE_LABEL,
            'fda drug label (openfda) · rxnorm (rxnav)': FDA_RXNORM_INTERACTION_SOURCE_LABEL
        };
        var lower = cleaned.toLowerCase();
        return sourceAliases[lower] || toTitleCaseLabel(cleaned);
    }

    /**
     * Convert inline markers ([UNVERIFIED:...], [Source: ...], and legacy [encounter history])
     * to DOM elements. Document sources become clickable links that open the in-panel PDF viewer.
     */
    function processInlineMarkers(text) {
        var frag = document.createDocumentFragment();
        // Combined pattern: unverified markers OR document source links OR [Source: ...] OR legacy [label]
        var pattern = /\[UNVERIFIED:\s*([^\]]+)\]|\[Source:\s*Doc\s*#(\d+)\s*-\s*([^\]]+)\]|\[Source:\s*([^\]]+)\]|\[([A-Za-z][A-Za-z0-9 _-]{2,})\]/g;
        var lastIndex = 0;
        var match;
        var found = false;

        while ((match = pattern.exec(text)) !== null) {
            found = true;
            // Add text before the marker
            if (match.index > lastIndex) {
                frag.appendChild(document.createTextNode(text.substring(lastIndex, match.index)));
            }

            if (match[1]) {
                // [UNVERIFIED: claim text]
                var warn = document.createElement('span');
                warn.className = 'copilot-unverified-claim';
                warn.textContent = '\u26A0\uFE0F ' + match[1];
                warn.title = 'This claim could not be verified against source data';
                frag.appendChild(warn);
            } else if (match[2]) {
                // [Source: Doc #ID - filename] → clickable link that opens in-panel PDF viewer
                var docId = match[2];
                var docName = match[3].trim();
                var link = document.createElement('a');
                link.className = 'copilot-doc-source-link';
                link.href = '#';
                link.title = 'View document: ' + docName;
                link.textContent = '[Source: ' + docName + ']';
                link.addEventListener('click', (function (id, name) {
                    return function (e) {
                        e.preventDefault();
                        showPdfViewer(id, name);
                    };
                })(docId, docName));
                frag.appendChild(link);
            } else if (match[4]) {
                // [Source: Guideline - ...] or [Source: Patient Record - ...] → styled span
                var sourceSpan = document.createElement('span');
                sourceSpan.className = 'copilot-source-inline';
                sourceSpan.textContent = 'Source: ' + normalizeLegacySourceLabel(match[4]);
                frag.appendChild(sourceSpan);
            } else if (match[5]) {
                // Legacy source marker style: [encounter history] → normalized source label
                var legacySource = normalizeLegacySourceLabel(match[5]);
                if (legacySource) {
                    var legacySourceSpan = document.createElement('span');
                    legacySourceSpan.className = 'copilot-source-inline';
                    legacySourceSpan.textContent = 'Source: ' + legacySource;
                    frag.appendChild(legacySourceSpan);
                } else {
                    frag.appendChild(document.createTextNode(match[0]));
                }
            }

            lastIndex = match.index + match[0].length;
        }

        if (lastIndex < text.length) {
            frag.appendChild(document.createTextNode(text.substring(lastIndex)));
        }

        return found ? frag : null;
    }

    // Keep backward compat — processUnverifiedMarkers delegates to the combined handler
    function processUnverifiedMarkers(text) {
        return processInlineMarkers(text);
    }

    var _sectionClasses = {
        'Patient Data': 'copilot-section-patient',
        'Clinical Guidelines': 'copilot-section-guidelines',
        'Recommendations': 'copilot-section-recommendations'
    };

    /**
     * Replace [[cite:N]] anchors with clickable superscript elements.
     * @param {string} text
     * @param {Array<object>} citations  Structured citations with cite_id
     * @returns {DocumentFragment}
     */
    function _makeCiteClickHandler(citation) {
        return function(e) {
            e.stopPropagation();
            // Patient documents with numeric IDs → always open the document viewer
            var hasNumericId = citation.source_id && /^\d+$/.test(String(citation.source_id));
            if (citation.source_type === 'patient_document' && hasNumericId) {
                showPdfViewer(citation.source_id, citation.document_name || 'Document', citation.bbox || null);
                return;
            }
            // OpenEMR tool results (medications, labs, FDA label text, etc.)
            if (citation.source_type === 'tool' || (citation.tool && !citation.source_type)) {
                var existingTool = root.querySelector('.copilot-cite-popup-active');
                if (existingTool) { existingTool.remove(); }
                var popupTool = document.createElement('div');
                popupTool.className = 'copilot-cite-popup copilot-cite-popup-active';
                var disp = formatCitationDisplay({
                    tool: citation.tool,
                    snippet: citation.snippet,
                    data: citation.data,
                    id: citation.id
                });
                var hdr = document.createElement('div');
                hdr.style.fontWeight = '600';
                hdr.style.marginBottom = '0.25rem';
                hdr.textContent = 'Source: ' + (disp.label || citation.tool);
                popupTool.appendChild(hdr);
                var quoteTool = citation.quote_or_value || citation.snippet || disp.body || '';
                // Legacy snippets were only interaction counts, not clinical text — hide them.
                if (quoteTool && /Medications Checked:\s*\d+\s*entries/i.test(quoteTool)
                    && /Interactions:\s*\d+\s*entries/i.test(quoteTool)
                    && quoteTool.length < 240) {
                    quoteTool = '';
                }
                if (quoteTool) {
                    var qEl = document.createElement('div');
                    qEl.style.fontStyle = 'italic';
                    qEl.textContent = '\u201c' + quoteTool.substring(0, 400) + (quoteTool.length > 400 ? '\u2026' : '') + '\u201d';
                    popupTool.appendChild(qEl);
                }
                var rectT = e.target.getBoundingClientRect();
                popupTool.style.position = 'fixed';
                popupTool.style.left = rectT.left + 'px';
                popupTool.style.top = (rectT.bottom + 4) + 'px';
                popupTool.style.zIndex = '10001';
                root.appendChild(popupTool);
                setTimeout(function() { popupTool.remove(); }, 8000);
                return;
            }
            // Guidelines, ehr_record, or non-viewable → show popup
            var existing = root.querySelector('.copilot-cite-popup-active');
            if (existing) { existing.remove(); }
            var popup = document.createElement('div');
            popup.className = 'copilot-cite-popup copilot-cite-popup-active';
            var srcLabel = '';
            if (citation.source_type === 'guideline') {
                srcLabel = 'Guideline: ' + getGuidelineDisplayName(citation.source_id || '');
            } else if (citation.source_type === 'ehr_record') {
                srcLabel = 'Source: OpenEMR Patient Record';
            } else if (citation.document_name) {
                srcLabel = 'Source: ' + citation.document_name;
            } else if (citation.source_id) {
                srcLabel = 'Source: Doc #' + citation.source_id;
            }
            if (citation.page_or_section) {
                srcLabel += ' (\u00a7' + citation.page_or_section + ')';
            }
            var srcDiv = document.createElement('div');
            srcDiv.style.fontWeight = '600';
            srcDiv.style.marginBottom = '0.25rem';
            srcDiv.textContent = srcLabel;
            popup.appendChild(srcDiv);
            if (citation.quote_or_value) {
                var quoteDiv = document.createElement('div');
                quoteDiv.style.fontStyle = 'italic';
                quoteDiv.textContent = '\u201c' + citation.quote_or_value + '\u201d';
                popup.appendChild(quoteDiv);
            }
            var rect = e.target.getBoundingClientRect();
            popup.style.position = 'fixed';
            popup.style.left = rect.left + 'px';
            popup.style.top = (rect.bottom + 4) + 'px';
            root.appendChild(popup);
            setTimeout(function() { popup.remove(); }, 5000);
        };
    }

    /**
     * @param {string} s
     * @returns {string}
     */
    function escapeRegExp(s) {
        return String(s).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    }

    /**
     * Assign sequential cite_id values to tool-only verification citations so they
     * can share the same [[cite:N]] UI as sidecar responses.
     *
     * @param {Array<object>} citations  Mutated in place
     */
    function assignToolCiteIdsToCitations(citations) {
        var max = 0;
        for (var i = 0; i < citations.length; i++) {
            var c = citations[i];
            if (!c || c.cite_id == null) {
                continue;
            }
            var n = parseInt(String(c.cite_id), 10);
            if (!isNaN(n) && n > max) {
                max = n;
            }
        }
        for (var j = 0; j < citations.length; j++) {
            var ct = citations[j];
            if (!ct || ct.cite_id != null || !ct.tool) {
                continue;
            }
            max += 1;
            ct.cite_id = max;
            ct.source_type = 'tool';
            if (!ct.quote_or_value && ct.snippet) {
                ct.quote_or_value = String(ct.snippet).substring(0, 400);
            }
        }
    }

    /**
     * Maps CitationParser-style [medications] tags to tool names when present in citations.
     * @const {Object<string, string>}
     */
    var LEGACY_SECTION_BRACKET_TO_TOOL = {
        demographics: 'get_patient_demographics',
        patient_demographics: 'get_patient_demographics',
        medications: 'get_active_medications',
        active_medications: 'get_active_medications',
        problems: 'get_problem_list',
        active_problems: 'get_problem_list',
        problem_list: 'get_problem_list',
        allergies: 'get_allergies',
        allergy_list: 'get_allergies',
        labs: 'get_recent_labs',
        recent_labs: 'get_recent_labs',
        vitals: 'get_vital_signs',
        /** Common LLM variant (matches Anthropic tool name style) */
        vital_signs: 'get_vital_signs',
        encounters: 'get_encounter_history',
        /** Common LLM variant (underscore) for encounter history tool output */
        encounter_history: 'get_encounter_history',
        immunizations: 'get_immunizations',
        preventive_care_gaps: 'get_preventive_care_gaps',
        preventive_care: 'get_preventive_care_gaps',
        drug_interactions: 'check_drug_interactions'
    };

    /**
     * Replace [medications]-style tags with [[cite:N]] when that tool appears in citations.
     *
     * @param {string} text
     * @param {Array<object>} citations
     * @returns {string}
     */
    function expandLegacyDataBracketTags(text, citations) {
        var toolToId = {};
        for (var i = 0; i < citations.length; i++) {
            var c = citations[i];
            if (!c || !c.tool || c.cite_id == null) {
                continue;
            }
            var idNum = parseInt(String(c.cite_id), 10);
            if (isNaN(idNum)) {
                continue;
            }
            toolToId[c.tool] = idNum;
        }
        return text.replace(/\[(\w+)\]/g, function (full, section) {
            var toolName = LEGACY_SECTION_BRACKET_TO_TOOL[section];
            if (!toolName) {
                return full;
            }
            var cid = toolToId[toolName];
            if (!cid) {
                return full;
            }
            return '[[' + 'cite:' + cid + ']]';
        });
    }

    /**
     * Collapse repeated identical cite anchors (e.g. after multiple source replacements).
     *
     * @param {string} text
     * @returns {string}
     */
    function collapseDuplicateAdjacentCites(text) {
        return text.replace(/(\[\[cite:(\d+)\]\])(?:\s*\1)+/g, '$1');
    }

    /**
     * Replace verbose [Source: …] and plain "Source: …" spans for tool-backed labels
     * with compact [[cite:N]] anchors.
     *
     * @param {string} text
     * @param {Array<object>} citations
     * @returns {string}
     */
    function expandVerboseToolSourcesToCiteAnchors(text, citations) {
        var out = text;
        var rows = [];
        for (var i = 0; i < citations.length; i++) {
            var c = citations[i];
            if (!c || !c.tool || c.cite_id == null) {
                continue;
            }
            var idNum = parseInt(String(c.cite_id), 10);
            if (isNaN(idNum)) {
                continue;
            }
            var formatted = formatCitationDisplay({
                tool: c.tool,
                snippet: c.snippet,
                data: c.data,
                id: c.id
            });
            var label = formatted.label;
            if (label) {
                rows.push({ id: idNum, label: label });
            }
            if (c.tool === 'check_drug_interactions') {
                rows.push({ id: idNum, label: 'Drug Interactions' });
                rows.push({ id: idNum, label: 'Drug Interaction' });
                rows.push({ id: idNum, label: 'Drug Interaction Check' });
            }
        }
        rows.sort(function (a, b) { return b.label.length - a.label.length; });
        var seen = {};
        for (var r = 0; r < rows.length; r++) {
            if (seen[rows[r].label]) {
                continue;
            }
            seen[rows[r].label] = true;
            var esc = escapeRegExp(rows[r].label);
            var anchor = '[[' + 'cite:' + rows[r].id + ']]';
            out = out.replace(new RegExp('\\[\\s*Source:\\s*' + esc + '\\s*\\]', 'gi'), anchor);
            out = out.replace(
                new RegExp('(^|[\\s>])Source:\\s*' + esc + '(?=\\s|$|[,.;:!?)\u2014\u2019\\]\\n])', 'gim'),
                '$1' + anchor
            );
        }
        return collapseDuplicateAdjacentCites(out);
    }

    /**
     * @param {string} rawContent
     * @param {Array<object>} rawCitations
     * @returns {{ text: string, citations: Array<object>, hasStructuredCitations: boolean }}
     */
    function stripMisleadingLabSourceNoise(text) {
        if (!text) {
            return text;
        }
        return text
            .replace(/\*+\s*Source:\s*Yes:?\s*\*+/gi, '')
            .replace(/\*+\s*Source:\s*No:?\s*\*+/gi, '')
            .replace(/\bSource:\s*Yes:?\s*/gi, '')
            .replace(/\bSource:\s*No:?\s*/gi, '')
            .replace(/\s*\[(?:NO|YES)\]:/gi, '')
            .replace(/\s*\[(?:NO|YES)\](?=\s*\()/gi, '');
    }

    function prepareAssistantCitationState(rawContent, rawCitations) {
        var citations = (rawCitations || []).map(function (c) { return Object.assign({}, c); });
        assignToolCiteIdsToCitations(citations);
        var text = stripMisleadingLabSourceNoise(rawContent || '');
        text = expandVerboseToolSourcesToCiteAnchors(text, citations);
        text = expandLegacyDataBracketTags(text, citations);
        text = collapseDuplicateAdjacentCites(text);
        var hasStructuredCitations = citations.some(function (c) { return c && c.cite_id != null; });
        return { text: text, citations: citations, hasStructuredCitations: hasStructuredCitations };
    }

    /**
     * Parse inline markdown bold syntax (**text**) in a string and return a
     * DocumentFragment with <strong> elements in place of the markers.
     * All other text is escaped safely via text nodes (no innerHTML).
     *
     * @param {string} text
     * @returns {DocumentFragment}
     */
    function renderInlineMarkdown(text) {
        var frag = document.createDocumentFragment();
        // Split on **...** spans; the capture group keeps the delimiters in the array.
        var parts = text.split(/(\*\*[^*\n]+\*\*)/g);
        for (var i = 0; i < parts.length; i++) {
            var part = parts[i];
            var boldMatch = part.match(/^\*\*([^*\n]+)\*\*$/);
            if (boldMatch) {
                var strong = document.createElement('strong');
                strong.textContent = boldMatch[1];
                frag.appendChild(strong);
            } else if (part) {
                frag.appendChild(document.createTextNode(part));
            }
        }
        return frag;
    }

    function renderCiteAnchors(text, citations) {
        var frag = document.createDocumentFragment();
        var citeLookup = {};
        for (var i = 0; i < citations.length; i++) {
            if (citations[i] && citations[i].cite_id != null) {
                var lk = parseInt(String(citations[i].cite_id), 10);
                if (!isNaN(lk)) {
                    citeLookup[lk] = citations[i];
                }
            }
        }

        var parts = text.split(/(\[\[cite:[\d,\s]+\]\])/g);
        for (var p = 0; p < parts.length; p++) {
            var part = parts[p];
            var citeMatch = part.match(/^\[\[cite:([\d,\s]+)\]\]$/);
            if (citeMatch) {
                // Handle comma-separated cite IDs like [[cite:4,5]]
                var citeIds = citeMatch[1].split(/[,\s]+/).filter(Boolean);
                if (citeIds.length > 1) {
                    for (var ci = 0; ci < citeIds.length; ci++) {
                        var multiId = parseInt(citeIds[ci], 10);
                        var multiCit = citeLookup[multiId];
                        if (ci > 0) { frag.appendChild(document.createTextNode(' ')); }
                        var multiSup = document.createElement('sup');
                        multiSup.className = 'copilot-cite-anchor';
                        multiSup.setAttribute('data-cite-id', multiId);
                        multiSup.textContent = '[' + multiId + ']';
                        if (multiCit) {
                            multiSup.title = multiCit.quote_or_value || '';
                            multiSup.addEventListener('click', _makeCiteClickHandler(multiCit));
                        }
                        frag.appendChild(multiSup);
                    }
                    continue;
                }
                var citeId = parseInt(citeMatch[1], 10);
                var cit = citeLookup[citeId];
                var sup = document.createElement('sup');
                sup.className = 'copilot-cite-anchor';
                sup.setAttribute('data-cite-id', citeId);
                sup.textContent = '[' + citeId + ']';
                if (cit) {
                    sup.title = cit.quote_or_value || '';
                    sup.addEventListener('click', _makeCiteClickHandler(cit));
                }
                frag.appendChild(sup);
            } else if (part) {
                frag.appendChild(renderInlineMarkdown(part));
            }
        }
        return frag;
    }

    function appendAssistantBodyContent(container, bodyText, hasStructuredCitations, citations) {
        if (!bodyText) {
            return;
        }
        if (hasStructuredCitations) {
            container.appendChild(renderCiteAnchors(bodyText, citations));
            return;
        }

        // Split multi-line sections so each line gets its own block element,
        // preventing numbered lists and bullet lines from running together.
        var sectionLines = bodyText.split('\n');
        for (var sl = 0; sl < sectionLines.length; sl++) {
            var sectionLine = sectionLines[sl];
            if (sectionLine === '') { continue; }
            var lineEl = document.createElement('div');
            lineEl.className = 'copilot-content-value';
            var unverifiedSection = processUnverifiedMarkers(sectionLine);
            if (unverifiedSection) {
                lineEl.appendChild(unverifiedSection);
            } else {
                lineEl.appendChild(renderInlineMarkdown(sectionLine));
            }
            container.appendChild(lineEl);
        }
    }

    /**
     * @param {{ text: string, citations: Array<object>, hasStructuredCitations: boolean }} prep
     */
    function formatAssistantContent(prep) {
        var text = prep.text;
        var citations = prep.citations;
        var hasStructuredCitations = prep.hasStructuredCitations;
        var frag = document.createDocumentFragment();

        // Split at ## section boundaries first so each header stays with ALL of its
        // body content (even when blank lines separate the header from its paragraphs).
        // Non-header blocks are then split by blank lines as before.
        var rawParts = text.split(/(?=^## )/m);
        var sections = [];
        for (var i = 0; i < rawParts.length; i++) {
            var part = rawParts[i].trim();
            if (!part) { continue; }
            if (/^## /.test(part)) {
                // Keep the whole ## block (header + body) as one unit.
                sections.push(part);
            } else {
                // Non-header content: split by blank lines as usual.
                var sub = part.split(/\n\n+/);
                for (var j = 0; j < sub.length; j++) {
                    if (sub[j].trim()) { sections.push(sub[j].trim()); }
                }
            }
        }

        for (var s = 0; s < sections.length; s++) {
            var section = sections[s].trim();
            if (section === '') { continue; }

            var div = document.createElement('div');

            // Detect structured section headers (## Patient Data, etc.)
            var headerMatch = section.match(/^## (.+)/);
            if (headerMatch) {
                var sectionName = headerMatch[1].trim();
                var bodyLines = section.replace(/^## .+\n?/, '').trim();

                if (_sectionClasses[sectionName]) {
                    div.className = 'copilot-content-section ' + _sectionClasses[sectionName];

                    // Supporting sections (Patient Data, Clinical Guidelines) are collapsed
                    // by default so Recommendations is the first thing the clinician sees.
                    var isCollapsible = (sectionName === 'Patient Data' || sectionName === 'Clinical Guidelines');

                    if (isCollapsible) {
                        // Use a JS click-toggle instead of native <details>/<summary>
                        // because <details> is unreliable inside OpenEMR's embedded context.
                        var colChip = document.createElement('span');
                        colChip.className = 'copilot-section-chip copilot-section-chip-collapsible';
                        colChip.textContent = sectionName;
                        div.appendChild(colChip);

                        var colBodyDiv = document.createElement('div');
                        colBodyDiv.className = 'copilot-content-value copilot-section-body-collapsed';
                        if (bodyLines) {
                            if (hasStructuredCitations) {
                                colBodyDiv.appendChild(renderCiteAnchors(bodyLines, citations));
                            } else {
                                colBodyDiv.appendChild(renderInlineMarkdown(bodyLines));
                            }
                        }
                        div.appendChild(colBodyDiv);

                        // Toggle handled by delegated listener on historyEl (see init block).
                    } else {
                        var chip = document.createElement('span');
                        chip.className = 'copilot-section-chip';
                        chip.textContent = sectionName;
                        div.appendChild(chip);

                        // Render remaining lines with cite anchors
                        if (bodyLines) {
                            var bodyDiv = document.createElement('div');
                            bodyDiv.className = 'copilot-content-value';
                            if (hasStructuredCitations) {
                                bodyDiv.appendChild(renderCiteAnchors(bodyLines, citations));
                            } else {
                                bodyDiv.appendChild(renderInlineMarkdown(bodyLines));
                            }
                            div.appendChild(bodyDiv);
                        }
                    }
                } else {
                    // Generic markdown "## Heading" should render as a section label,
                    // not as literal "##" text.
                    div.className = 'copilot-content-section';
                    var markdownLabel = document.createElement('div');
                    markdownLabel.className = 'copilot-content-label';
                    markdownLabel.textContent = sectionName;
                    div.appendChild(markdownLabel);
                    appendAssistantBodyContent(div, bodyLines, hasStructuredCitations, citations);
                }
            } else if (patientLinePattern.test(section)) {
                div.className = 'copilot-content-patient';
                div.textContent = section;
            } else if (sectionLabelPattern.test(section)) {
                div.className = 'copilot-content-section';
                var lines = section.split('\n');
                var headerLine = lines[0];
                var labelMatch = headerLine.match(sectionLabelPattern);
                var labelText = labelMatch ? labelMatch[0] : headerLine;
                var headerRemainder = labelMatch ? headerLine.slice(labelText.length).trim() : '';
                var label = document.createElement('div');
                label.className = 'copilot-content-label';
                label.textContent = labelText;

                // Capitalize bullet-point entries in the Allergies section to normalize
                // data that may be stored in lowercase (e.g. "shellfish" → "Shellfish").
                var isAllergiesSection = labelText === 'Allergies:';

                div.appendChild(label);
                if (headerRemainder !== '') {
                    var hval = document.createElement('div');
                    hval.className = 'copilot-content-value';
                    if (noneOnFilePattern.test(headerRemainder)) {
                        hval.classList.add('copilot-content-empty');
                    }
                    if (hasStructuredCitations && /\[\[cite:/.test(headerRemainder)) {
                        hval.appendChild(renderCiteAnchors(headerRemainder, citations));
                    } else {
                        var unverified = processUnverifiedMarkers(headerRemainder);
                        if (unverified) {
                            hval.appendChild(unverified);
                        } else {
                            hval.appendChild(renderInlineMarkdown(headerRemainder));
                        }
                    }
                    div.appendChild(hval);
                }
                for (var l = 1; l < lines.length; l++) {
                    var lineText = lines[l];
                    if (isAllergiesSection && lineText.startsWith('• ')) {
                        var afterBullet = lineText.slice(2);
                        lineText = '• ' + afterBullet.charAt(0).toUpperCase() + afterBullet.slice(1);
                    }
                    var val = document.createElement('div');
                    val.className = 'copilot-content-value';
                    if (noneOnFilePattern.test(lineText)) {
                        val.classList.add('copilot-content-empty');
                    }
                    if (hasStructuredCitations && /\[\[cite:/.test(lineText)) {
                        val.appendChild(renderCiteAnchors(lineText, citations));
                    } else {
                        var unverifiedLine = processUnverifiedMarkers(lineText);
                        if (unverifiedLine) {
                            val.appendChild(unverifiedLine);
                        } else {
                            val.appendChild(renderInlineMarkdown(lineText));
                        }
                    }
                    div.appendChild(val);
                }
            } else {
                div.className = 'copilot-content-section';
                appendAssistantBodyContent(div, section, hasStructuredCitations, citations);
            }
            frag.appendChild(div);
        }
        return frag;
    }

    function renderMessageCard(message, scrollToTop) {
        if (!historyEl) {
            return;
        }
        var card = document.createElement('div');
        card.className = 'copilot-message copilot-message-' + (message.role === 'You' ? 'user' : 'assistant');
        var topRow = document.createElement('div');
        topRow.className = 'copilot-message-top';
        var isAssistant = message.role !== 'You';
        var badge = document.createElement('span');
        badge.className = 'copilot-role-badge' + (isAssistant ? ' copilot-role-badge-assistant' : '');
        badge.textContent = message.role;
        topRow.appendChild(badge);

        // Verification badge for assistant messages
        if (isAssistant && message.verification) {
            var verifyBadge = renderVerificationBadge(message.verification);
            if (verifyBadge) {
                topRow.appendChild(verifyBadge);
            }
        }

        if (message.meta) {
            var meta = document.createElement('span');
            meta.className = 'copilot-message-meta';
            meta.textContent = message.meta;
            topRow.appendChild(meta);
        }
        var body = document.createElement('div');
        body.className = 'copilot-message-body';
        var citePrep = null;
        if (isAssistant) {
            citePrep = prepareAssistantCitationState(message.content || '', message.citations || []);
            body.appendChild(formatAssistantContent(citePrep));
        } else {
            body.textContent = message.content || '';
        }
        card.appendChild(topRow);
        card.appendChild(body);

        // Error report link for assistant messages that carry a request_id
        if (isAssistant && message.requestId) {
            var feedbackRow = document.createElement('div');
            feedbackRow.className = 'copilot-feedback-row';
            var reportBtn = document.createElement('button');
            reportBtn.type = 'button';
            reportBtn.className = 'copilot-feedback-btn copilot-feedback-report';
            reportBtn.textContent = 'Report an error with this response';
            reportBtn.addEventListener('click', function () {
                sendFeedback(message.requestId, 'down', feedbackRow);
            });
            feedbackRow.appendChild(reportBtn);
            card.appendChild(feedbackRow);
        }

        // Render source attribution list for assistant messages with citations.
        if (isAssistant && citePrep && Array.isArray(citePrep.citations) && citePrep.citations.length > 0) {
            var cites = citePrep.citations;
            var grouped = formatGroupedSources(cites);
            var hasSidecarSources = grouped.documents.length > 0 || grouped.guidelines.length > 0;
            var toolCitations = cites.filter(function (c) {
                return c && c.source_type === 'tool' && c.tool;
            });

            if (hasSidecarSources) {
                // Grouped footer for document + guideline citations (sidecar path)
                var sourcesDiv = document.createElement('div');
                sourcesDiv.className = 'copilot-sources copilot-sources-grouped';

                if (grouped.documents.length > 0) {
                    var docGroup = document.createElement('div');
                    docGroup.className = 'copilot-source-group';
                    var docLabel = document.createElement('span');
                    docLabel.className = 'copilot-sources-label';
                    docLabel.textContent = 'Patient Documents: ';
                    docGroup.appendChild(docLabel);
                    for (var di = 0; di < grouped.documents.length; di++) {
                        var doc = grouped.documents[di];
                        if (di > 0) { docGroup.appendChild(document.createTextNode(' ')); }
                        var docTag = document.createElement('span');
                        docTag.className = 'copilot-source-tag copilot-source-tag-document';
                        docTag.textContent = doc.document_name || ('Doc #' + doc.source_id);
                        docTag.addEventListener('click', (function(d) {
                            return function() {
                                // Only open viewer for numeric document IDs (not "OpenEMR" etc.)
                                if (d.source_id && /^\d+$/.test(d.source_id)) {
                                    showPdfViewer(d.source_id, d.document_name || 'Document', d.bbox || null);
                                }
                            };
                        })(doc));
                        docGroup.appendChild(docTag);
                    }
                    sourcesDiv.appendChild(docGroup);
                }

                if (grouped.guidelines.length > 0) {
                    var guideGroup = document.createElement('div');
                    guideGroup.className = 'copilot-source-group';
                    var guideLabel = document.createElement('span');
                    guideLabel.className = 'copilot-sources-label';
                    guideLabel.textContent = 'Guidelines: ';
                    guideGroup.appendChild(guideLabel);
                    for (var gi = 0; gi < grouped.guidelines.length; gi++) {
                        var guide = grouped.guidelines[gi];
                        if (gi > 0) { guideGroup.appendChild(document.createTextNode(' ')); }
                        var guideTag = document.createElement('span');
                        guideTag.className = 'copilot-source-tag copilot-source-tag-guideline';
                        guideTag.textContent = getGuidelineDisplayName(guide.source_id || '');
                        guideTag.title = guide.quote_or_value || '';
                        guideTag.style.cursor = 'pointer';
                        guideTag.addEventListener('click', (function(g) {
                            return function(e) {
                                e.stopPropagation();
                                var existing = root.querySelector('.copilot-cite-popup-active');
                                if (existing) { existing.remove(); }
                                var popup = document.createElement('div');
                                popup.className = 'copilot-cite-popup copilot-cite-popup-active';
                                var srcLabel = 'Guideline: ' + getGuidelineDisplayName(g.source_id || '');
                                var quoteText = g.quote_or_value || '';
                                var section = g.page_or_section ? ' §' + g.page_or_section : '';
                                var body = quoteText
                                    ? ('"' + quoteText.substring(0, 280) + (quoteText.length > 280 ? '…' : '') + '"' + section)
                                    : srcLabel;
                                popup.innerHTML =
                                    '<div class="copilot-cite-popup-source">' + srcLabel + '</div>' +
                                    '<div class="copilot-cite-popup-body">' + body.replace(/</g, '&lt;').replace(/>/g, '&gt;') + '</div>';
                                var rect = guideTag.getBoundingClientRect();
                                popup.style.position = 'fixed';
                                popup.style.left = rect.left + 'px';
                                popup.style.top = (rect.bottom + 4) + 'px';
                                popup.style.zIndex = '10001';
                                root.appendChild(popup);
                                setTimeout(function() { popup.remove(); }, 5000);
                            };
                        })(guide));
                        guideGroup.appendChild(guideTag);
                    }
                    sourcesDiv.appendChild(guideGroup);
                }

                if (toolCitations.length > 0) {
                    var toolGroup = document.createElement('div');
                    toolGroup.className = 'copilot-source-group';
                    var toolGrpLabel = document.createElement('span');
                    toolGrpLabel.className = 'copilot-sources-label';
                    toolGrpLabel.textContent = 'OpenEMR tools: ';
                    toolGroup.appendChild(toolGrpLabel);
                    var seenTool = {};
                    for (var ti = 0; ti < toolCitations.length; ti++) {
                        var tc = toolCitations[ti];
                        var tkey = tc.tool + ':' + String(tc.cite_id);
                        if (seenTool[tkey]) { continue; }
                        seenTool[tkey] = true;
                        if (Object.keys(seenTool).length > 1) { toolGroup.appendChild(document.createTextNode(' ')); }
                        var tTag = document.createElement('span');
                        tTag.className = 'copilot-source-tag copilot-source-tag-guideline';
                        var tDisp = getToolDisplayName(tc.tool);
                        tTag.textContent = '[' + String(tc.cite_id) + '] ' + tDisp;
                        tTag.title = tc.quote_or_value || tc.snippet || '';
                        tTag.style.cursor = 'pointer';
                        tTag.addEventListener('click', _makeCiteClickHandler(tc));
                        toolGroup.appendChild(tTag);
                    }
                    sourcesDiv.appendChild(toolGroup);
                }

                card.appendChild(sourcesDiv);
            } else {
                // Legacy flat footer for tool-only (and mixed) citations
                var sourcesDiv = document.createElement('div');
                sourcesDiv.className = 'copilot-sources';
                var sourcesLabel = document.createElement('span');
                sourcesLabel.className = 'copilot-sources-label';
                sourcesLabel.textContent = 'Sources: ';
                sourcesDiv.appendChild(sourcesLabel);
                var seen = {};
                for (var ci = 0; ci < cites.length; ci++) {
                    var cit = cites[ci];
                    var displayKey, displayLabel, snippetText, popupContent;

                    if (cit.source_type && cit.source_type !== 'tool') {
                        displayKey = cit.source_id || cit.field_or_chunk_id || '';
                        if (!displayKey) { continue; }
                        if (seen[displayKey]) { continue; }
                        displayLabel = getGuidelineDisplayName(cit.source_id || '');
                        var quoteText = cit.quote_or_value || '';
                        var section = cit.page_or_section ? ' (\u00a7' + cit.page_or_section + ')' : '';
                        popupContent = quoteText
                            ? ('"' + quoteText.substring(0, 280) + (quoteText.length > 280 ? '\u2026' : '') + '"' + section)
                            : (displayLabel + section);
                    } else {
                        var toolName = cit.tool || cit.name || '';
                        if (!toolName || seen[toolName]) { continue; }
                        var rawSnippet = cit.snippet || '';
                        if (/tool_exception|error/i.test(rawSnippet) && /failed to fetch/i.test(rawSnippet)) {
                            continue;
                        }
                        displayKey = toolName;
                        displayLabel = getToolDisplayName(toolName);
                        snippetText = formatSnippet(rawSnippet);
                        popupContent = snippetText || 'Data from ' + displayLabel;
                    }

                    seen[displayKey] = true;
                    if (Object.keys(seen).length > 1) {
                        sourcesDiv.appendChild(document.createTextNode(' '));
                    }
                    var tagWrapper = document.createElement('span');
                    tagWrapper.className = 'copilot-source-wrapper';
                    var sourceTag = document.createElement('span');
                    sourceTag.className = 'copilot-source-tag';
                    if (cit.cite_id != null && (cit.source_type === 'tool' || cit.tool)) {
                        sourceTag.textContent = '[' + String(cit.cite_id) + '] ' + displayLabel;
                    } else {
                        sourceTag.textContent = displayLabel;
                    }
                    tagWrapper.appendChild(sourceTag);

                    var popup = document.createElement('div');
                    popup.className = 'copilot-source-popup';
                    popup.style.display = 'none';
                    popup.textContent = popupContent;
                    sourceTag.addEventListener('click', (function(p) {
                        return function(e) {
                            e.stopPropagation();
                            var allPopups = root.querySelectorAll('.copilot-source-popup');
                            for (var pi = 0; pi < allPopups.length; pi++) {
                                if (allPopups[pi] !== p) { allPopups[pi].style.display = 'none'; }
                            }
                            p.style.display = p.style.display === 'none' ? 'block' : 'none';
                        };
                    })(popup));
                    tagWrapper.appendChild(popup);
                    sourcesDiv.appendChild(tagWrapper);
                }
                card.appendChild(sourcesDiv);
            }
        }

        if (message.footer) {
            var footer = document.createElement('div');
            footer.className = 'copilot-message-footer';
            footer.textContent = message.footer;
            card.appendChild(footer);
        }
        historyEl.appendChild(card);
        if (scrollToTop) {
            historyEl.scrollTop = card.offsetTop;
        } else {
            historyEl.scrollTop = historyEl.scrollHeight;
        }
    }

    function resolveApiBaseUrl() {
        if (typeof window.webroot_url === 'string') {
            const value = window.webroot_url.trim();
            if (value !== '' && value !== 'undefined' && value !== 'null') {
                return value;
            }
        }
        return window.location.origin;
    }

    /**
     * OpenEMR JsonResponse often wraps payload in { data: ... }.
     * @param {object} payload
     * @returns {object}
     */
    function unwrapApiPayload(payload) {
        if (payload && typeof payload === 'object' && Object.prototype.hasOwnProperty.call(payload, 'data')) {
            return payload.data;
        }
        return payload;
    }

    function formatHistoryMessage(msg) {
        var role = msg.role === 'user' ? 'You' : 'Copilot';
        var verification = null;
        if (msg.verification_status) {
            verification = { status: msg.verification_status };
        }
        var citationCount = Array.isArray(msg.citations) ? msg.citations.length : 0;
        var footer = formatStatusLine(verification, citationCount);
        var meta = msg.created_at ? String(msg.created_at) : '';
        return {
            role: role,
            content: msg.content != null ? String(msg.content) : '',
            footer: footer,
            meta: meta,
            citations: msg.citations || [],
            verification: verification
        };
    }

    function setLoadingState(isLoading) {
        state.isLoading = isLoading;
        if (messageInput) {
            messageInput.disabled = isLoading;
        }
        if (sendButton) {
            sendButton.disabled = isLoading;
        }
        if (newButton) {
            newButton.disabled = isLoading;
        }
        if (clearButton) {
            clearButton.disabled = isLoading;
        }
        if (retryButton) {
            retryButton.disabled = isLoading || !state.lastUserMessage;
        }
        if (isLoading) {
            state.loadingNode = {
                role: 'Copilot',
                content: 'Preparing a response...',
                footer: 'Working',
                meta: ''
            };
            renderMessageCard(state.loadingNode);
        } else if (historyEl && state.loadingNode) {
            var loadingCards = historyEl.querySelectorAll('.copilot-message .copilot-message-body');
            for (var i = loadingCards.length - 1; i >= 0; i--) {
                if (loadingCards[i].textContent === 'Preparing a response...') {
                    var parent = loadingCards[i].closest('.copilot-message');
                    if (parent) {
                        parent.remove();
                        break;
                    }
                }
            }
            state.loadingNode = null;
        }
    }

    function mapErrorMessage(status, raw, payload) {
        if (status === 400) {
            return 'No active patient in session. Open a patient chart first.';
        }
        if (status === 403) {
            return 'You are not authorized to access this patient context.';
        }
        if (status === 503) {
            return 'Clinical Co-Pilot is currently unavailable. Check module settings.';
        }
        if (raw && raw.error) {
            return String(raw.error);
        }
        return payload.message || payload.error || 'Request failed (' + status + ')';
    }

    function renderError(status, raw, payload, recoverable) {
        renderMessageCard({
            role: 'Copilot',
            content: mapErrorMessage(status, raw, payload),
            footer: recoverable ? 'You can retry the last request.' : ''
        });
        if (retryButton) {
            retryButton.disabled = !recoverable || !state.lastUserMessage;
        }
    }

    async function loadHistoryIfAny() {
        if (!state.conversationId) {
            return;
        }
        var apiCsrf = getApiCsrfToken();
        if (!apiCsrf) {
            return;
        }
        try {
            if (typeof top !== 'undefined' && typeof top.restoreSession === 'function') {
                top.restoreSession();
            }
            var url = resolveApiBaseUrl() + '/apis/default/api/copilot/history/' + encodeURIComponent(state.conversationId);
            var response = await fetch(url, {
                method: 'GET',
                credentials: 'same-origin',
                headers: { APICSRFTOKEN: apiCsrf }
            });
            var payload = await response.json().catch(function () { return {}; });
            var raw = unwrapApiPayload(payload);
            if (!response.ok) {
                return;
            }
            var messages = raw && raw.messages;
            if (!Array.isArray(messages) || messages.length === 0) {
                return;
            }
            state.hadHistoryFromServer = true;
            clearTranscriptView();
            messages.forEach(function (msg) {
                if (!msg || typeof msg !== 'object') {
                    return;
                }
                renderMessageCard(formatHistoryMessage(msg));
            });
        } catch (ignore) {
        }
    }

    var categoryOrder = ['pre-visit-briefing', 'medications', 'labs', 'visit-history', 'preventive-care', 'vitals'];
    var activeTab = categoryOrder[0];

    function renderSuggestions() {
        if (!suggestionsEl) {
            return;
        }
        suggestionsEl.innerHTML = '';

        // Tab row
        var tabRow = document.createElement('div');
        tabRow.className = 'copilot-tab-row';
        categoryOrder.forEach(function (cat) {
            var tab = document.createElement('button');
            tab.type = 'button';
            tab.className = 'copilot-tab' + (cat === activeTab ? ' copilot-tab-active' : '');
            tab.textContent = categoryLabels[cat] || cat;
            tab.addEventListener('click', function () {
                activeTab = cat;
                renderSuggestions();
            });
            tabRow.appendChild(tab);
        });
        suggestionsEl.appendChild(tabRow);

        // Chips for active tab
        var chips = document.createElement('div');
        chips.className = 'copilot-suggestion-chips';
        suggestedPrompts.forEach(function (prompt) {
            if (prompt.category !== activeTab) {
                return;
            }
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'copilot-chip';
            btn.textContent = prompt.label;
            btn.setAttribute('data-prompt-category', prompt.category);
            btn.addEventListener('click', function () {
                hideSuggestions();
                if (prompt.autoSubmit) {
                    sendMessage(prompt.label);
                } else if (messageInput) {
                    messageInput.value = prompt.label;
                    messageInput.focus();
                    var bracketOpen = prompt.label.indexOf('[');
                    var bracketClose = prompt.label.indexOf(']');
                    if (bracketOpen !== -1 && bracketClose !== -1) {
                        messageInput.setSelectionRange(bracketOpen + 1, bracketClose);
                    }
                }
            });
            chips.appendChild(btn);
        });
        suggestionsEl.appendChild(chips);
        suggestionsEl.style.display = '';
    }

    function hideSuggestions() {
        if (suggestionsEl) {
            suggestionsEl.style.display = 'none';
        }
    }

    function startNewConversation() {
        state.conversationId = '';
        state.hadHistoryFromServer = false;
        state.lastUserMessage = '';
        if (retryButton) {
            retryButton.disabled = true;
        }
        try {
            sessionStorage.removeItem(conversationStorageKey);
        } catch (ignore) {
        }
        clearTranscriptView();
        renderSuggestions();
    }

    function retryLastRequest() {
        if (!state.lastUserMessage || state.isLoading) {
            return;
        }
        sendMessage(state.lastUserMessage, true);
    }

    async function fetchBriefing() {
        if (state.isLoading) {
            return;
        }
        hideSuggestions();
        setLoadingState(true);

        try {
            if (typeof top !== 'undefined' && typeof top.restoreSession === 'function') {
                top.restoreSession();
            }
            var apiCsrf = getApiCsrfToken();
            if (!apiCsrf) {
                setLoadingState(false);
                renderError(0, { error: 'Missing API CSRF token. Reload the patient chart.' }, {}, false);
                return;
            }
            const response = await fetch(resolveApiBaseUrl() + '/apis/default/api/copilot/briefing', {
                method: 'GET',
                credentials: 'same-origin',
                headers: { 'APICSRFTOKEN': apiCsrf }
            });
            const payload = await response.json().catch(function () { return {}; });
            const raw = unwrapApiPayload(payload);

            if (!response.ok) {
                setLoadingState(false);
                renderError(response.status, raw || {}, payload || {}, response.status >= 500 || response.status === 0);
                renderSuggestions();
                return;
            }

            const data = raw || {};
            state.conversationId = data.conversationId || state.conversationId;
            persistConversationId();
            cacheBriefing(data);

            var body = data.content || 'No response content returned.';
            var citationCount = Array.isArray(data.citations) ? data.citations.length : 0;
            var footer = formatStatusLine(data.verification || null, citationCount);
            renderMessageCard({
                role: 'Copilot',
                content: body,
                footer: footer,
                citations: data.citations || [],
                verification: data.verification || null,
                requestId: data.request_id || ''
            }, true);
            setLoadingState(false);
            renderSuggestions();
        } catch (error) {
            setLoadingState(false);
            renderError(0, { error: 'Unable to load patient briefing.' }, {}, true);
            renderSuggestions();
        }
    }

    function sendFeedback(requestId, rating, feedbackRow) {
        if (!requestId || !rating) {
            return;
        }
        // Optimistic UI: replace button with confirmation text immediately.
        var reportBtn = feedbackRow.querySelector('.copilot-feedback-report');
        if (reportBtn) {
            reportBtn.disabled = true;
            reportBtn.textContent = 'Error reported — thank you';
        }

        var csrf = (root ? root.dataset.apiCsrf : null) || '';
        fetch('/api/copilot/feedback', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrf
            },
            body: JSON.stringify({
                request_id: requestId,
                rating: rating,
                conversation_id: state.conversationId || ''
            })
        }).catch(function () {
            // Re-enable on network failure so the clinician can retry.
            if (reportBtn) {
                reportBtn.disabled = false;
                reportBtn.textContent = 'Report an error with this response';
            }
        });
    }

    async function sendMessage(initialMessage, isRetry) {
        const message = initialMessage || (messageInput ? messageInput.value.trim() : '');
        if (!message || state.isLoading) {
            return;
        }
        hideSuggestions();
        if (!isRetry) {
            state.lastUserMessage = message;
        }
        renderMessageCard({ role: 'You', content: message });
        if (messageInput && !initialMessage) {
            messageInput.value = '';
        }
        setLoadingState(true);

        try {
            if (typeof top !== 'undefined' && typeof top.restoreSession === 'function') {
                top.restoreSession();
            }
            var apiCsrf = getApiCsrfToken();
            if (!apiCsrf) {
                setLoadingState(false);
                renderError(0, { error: 'Missing API CSRF token. Reload the patient chart.' }, {}, false);
                return;
            }
            const response = await fetch(resolveApiBaseUrl() + '/apis/default/api/copilot/chat', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'APICSRFTOKEN': apiCsrf
                },
                body: JSON.stringify({
                    message: message,
                    conversationId: state.conversationId
                })
            });
            const payload = await response.json().catch(function () { return {}; });
            const raw = unwrapApiPayload(payload);

            if (!response.ok) {
                setLoadingState(false);
                renderError(response.status, raw || {}, payload || {}, response.status >= 500 || response.status === 0);
                renderSuggestions();
                return;
            }

            const data = raw || {};
            state.conversationId = data.conversationId || state.conversationId;
            persistConversationId();
            if (message === 'Prepare a pre-visit briefing.') {
                cacheBriefing(data);
            }

            // Stash extracted document data (strict-schema JSON) for the dev debug panel
            if (data.tool_results && data.tool_results.extracted_data) {
                state.lastExtractionDebug = { extracted_data: data.tool_results.extracted_data };
            }
            var body = data.content || 'No response content returned.';
            var citationCount = Array.isArray(data.citations) ? data.citations.length : 0;
            var footer = formatStatusLine(data.verification || null, citationCount);
            renderMessageCard({
                role: 'Copilot',
                content: body,
                footer: footer,
                citations: data.citations || [],
                verification: data.verification || null,
                requestId: data.request_id || ''
            }, true);
            setLoadingState(false);
            renderSuggestions();
        } catch (error) {
            setLoadingState(false);
            renderError(0, { error: 'Unable to process request at this time.' }, {}, true);
            renderSuggestions();
        }
    }

    if (sendButton) {
        sendButton.addEventListener('click', function () {
            hideSuggestions();
            sendMessage();
        });
    }

    // Dismiss floating citation popups on outside click
    document.addEventListener('click', function () {
        var popup = root.querySelector('.copilot-cite-popup-active');
        if (popup) { popup.remove(); }
    });
    if (newButton) {
        newButton.addEventListener('click', function () {
            hideDocumentsPanel();
            hideBackButton();
            startNewConversation();
        });
    }
    if (historyButton) {
        historyButton.addEventListener('click', function () {
            restoreConversationId();
            loadHistoryIfAny();
            showBackButton();
        });
    }
    if (clearButton) {
        clearButton.addEventListener('click', function () {
            hideDocumentsPanel();
            hideBackButton();
            clearTranscriptView();
        });
    }
    if (retryButton) {
        retryButton.addEventListener('click', function () {
            retryLastRequest();
        });
    }

    if (messageInput) {
        messageInput.addEventListener('input', function () {
            if (messageInput.value.trim() === '') {
                renderSuggestions();
            } else {
                hideSuggestions();
            }
        });
        messageInput.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' && !event.shiftKey) {
                event.preventDefault();
                hideSuggestions();
                sendMessage();
            }
        });
    }

    // Close citation and source popups on outside click
    document.addEventListener('click', function (e) {
        if (!e.target.closest('.copilot-citation-wrapper')) {
            var popups = root.querySelectorAll('.copilot-citation-popup');
            for (var i = 0; i < popups.length; i++) {
                popups[i].style.display = 'none';
            }
        }
        if (!e.target.closest('.copilot-source-wrapper')) {
            var sourcePopups = root.querySelectorAll('.copilot-source-popup');
            for (var j = 0; j < sourcePopups.length; j++) {
                sourcePopups[j].style.display = 'none';
            }
        }
    });

    (function initResize() {
        var handle = document.getElementById('copilot-resize-handle');
        if (!handle) {
            return;
        }
        var startX, startY, startW, startH;
        handle.addEventListener('mousedown', function (e) {
            e.preventDefault();
            startX = e.clientX;
            startY = e.clientY;
            startW = root.offsetWidth;
            startH = root.offsetHeight;
            document.addEventListener('mousemove', onMove);
            document.addEventListener('mouseup', onUp);
        });
        handle.addEventListener('touchstart', function (e) {
            var t = e.touches[0];
            startX = t.clientX;
            startY = t.clientY;
            startW = root.offsetWidth;
            startH = root.offsetHeight;
            document.addEventListener('touchmove', onTouchMove);
            document.addEventListener('touchend', onTouchEnd);
        });
        function onMove(e) {
            root.style.width = Math.max(300, startW - (e.clientX - startX)) + 'px';
            root.style.height = Math.max(320, startH - (e.clientY - startY)) + 'px';
        }
        function onUp() {
            document.removeEventListener('mousemove', onMove);
            document.removeEventListener('mouseup', onUp);
        }
        function onTouchMove(e) {
            var t = e.touches[0];
            root.style.width = Math.max(300, startW - (t.clientX - startX)) + 'px';
            root.style.height = Math.max(320, startH - (t.clientY - startY)) + 'px';
        }
        function onTouchEnd() {
            document.removeEventListener('touchmove', onTouchMove);
            document.removeEventListener('touchend', onTouchEnd);
        }
    })();

    renderSuggestions();

    var cachedBriefing = restoreCachedBriefing();
    if (cachedBriefing) {

        var citationCount = Array.isArray(cachedBriefing.citations) ? cachedBriefing.citations.length : 0;
        renderMessageCard({
            role: 'Copilot',
            content: cachedBriefing.content,
            footer: formatStatusLine(cachedBriefing.verification || null, citationCount),
            citations: cachedBriefing.citations || [],
            verification: cachedBriefing.verification || null
        }, true);
    } else {
        fetchBriefing();
    }

    triggerExtraction();
    // Seed known-doc IDs so the upload watcher has a baseline, then start polling
    (async function () {
        var apiCsrf = getApiCsrfToken();
        if (!apiCsrf) { startDocumentWatcher(); return; }
        try {
            if (typeof top !== 'undefined' && typeof top.restoreSession === 'function') {
                top.restoreSession();
            }
            var resp = await fetch(resolveApiBaseUrl() + '/apis/default/api/copilot/documents', {
                method: 'GET', credentials: 'same-origin',
                headers: { APICSRFTOKEN: apiCsrf }
            });
            var pl = await resp.json().catch(function () { return {}; });
            var docs = unwrapApiPayload(pl);
            if (resp.ok && Array.isArray(docs)) { seedKnownDocs(docs); }
        } catch (e) { /* non-critical */ }
        startDocumentWatcher();
    })();

    // Expose reinit for patient switches. The demographics iframe calls this
    // via the inline bootstrap script when a new patient is loaded.
    window.ClinicalCopilot = {
        reinit: function (newPid, newCsrf) {
            pid = String(newPid);
            state.pid = pid;
            state.conversationId = '';
            state.hadHistoryFromServer = false;
            state.lastUserMessage = '';
            state.isLoading = false;
            state.loadingNode = null;
            root.dataset.pid = pid;
            root.dataset.apiCsrf = newCsrf;
            conversationStorageKey = 'clinicalCopilotConversation:' + pid;
            briefingCacheKey = 'clinicalCopilotBriefing:v' + BRIEFING_CACHE_VERSION + ':' + pid;
            collapsedStorageKey = 'clinicalCopilotCollapsed:' + pid;
            activeTab = categoryOrder[0];
            if (retryButton) { retryButton.disabled = true; }
            if (sendButton) { sendButton.disabled = false; }
            if (messageInput) { messageInput.disabled = false; messageInput.value = ''; }
            clearTranscriptView();
            docsPanelActive = false;
            if (docsPanel) { docsPanel.style.display = 'none'; docsPanel.innerHTML = ''; }
            if (historyEl) { historyEl.style.display = ''; }
            if (suggestionsEl) { suggestionsEl.style.display = ''; }
            var composer = root.querySelector('.copilot-composer');
            if (composer) { composer.style.display = ''; }
            renderSuggestions();
            var cached = restoreCachedBriefing();
            if (cached) {

                var count = Array.isArray(cached.citations) ? cached.citations.length : 0;
                renderMessageCard({
                    role: 'Copilot',
                    content: cached.content,
                    footer: formatStatusLine(cached.verification || null, count),
                    citations: cached.citations || [],
                    verification: cached.verification || null
                }, true);
            } else {
                fetchBriefing();
            }
            triggerExtraction();
            // Reset watcher for new patient
            _knownDocIds = {};
            startDocumentWatcher();
        }
    };
})();
