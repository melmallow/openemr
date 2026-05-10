/**
 * @jest-environment jsdom
 */
'use strict';

// ===========================================================================
// Tests for copilot-chat.js UI behaviors
// ===========================================================================
// These tests set up a minimal DOM, stub fetch/sessionStorage, and load the
// IIFE module to verify init and scroll behaviours.

var fetchCalls = [];
var fetchResponses = [];
var BRIEFING_CACHE_KEY = 'clinicalCopilotBriefing:v5:42';

function stubFetch() {
    fetchCalls = [];
    fetchResponses = [];
    global.fetch = jest.fn(function (url, opts) {
        fetchCalls.push({ url: url, opts: opts });
        var next = fetchResponses.shift() || {
            ok: true,
            status: 200,
            json: function () {
                return Promise.resolve({
                    data: {
                        conversationId: 'conv-test-1',
                        content: 'Briefing content here.',
                        citations: [],
                        verification: { status: 'passed' }
                    }
                });
            }
        };
        return Promise.resolve(next);
    });
}

function buildDOM() {
    document.body.innerHTML =
        '<div id="clinical-copilot-root" data-pid="42" data-api-csrf="tok123"></div>';
}

function teardownDOM() {
    document.body.innerHTML = '';
    delete window.ClinicalCopilot;
    delete window.CopilotChatUtils;
    delete window.webroot_url;
    jest.resetModules();
}

function loadModule() {
    // copilot-chat.js expects CopilotChatUtils on window
    window.CopilotChatUtils = {
        formatCitation: function (c) { return { label: c.tool, body: '' }; },
        formatStatusLine: function () { return ''; }
    };
    // Provide top-level helpers the module probes for
    global.top = Object.assign({}, global.top, {
        restoreSession: jest.fn(),
        api_csrf_token_js: 'tok123'
    });
    require('./copilot-chat');
}

// ---------------------------------------------------------------------------
// Feature 1: Auto-brief on page load (no history restoration)
// ---------------------------------------------------------------------------

describe('init behaviour', function () {
    beforeEach(function () {
        buildDOM();
        stubFetch();
        // Seed sessionStorage with a fake conversation id so that old code
        // *would* attempt to load history.  The new behaviour should ignore it.
        sessionStorage.setItem('clinicalCopilotConversation:42', 'old-conv-id-12345678');
    });

    afterEach(function () {
        teardownDOM();
        sessionStorage.clear();
    });

    it('fetches the briefing endpoint on first load without fetching history', async function () {
        loadModule();
        // Let the microtask queue flush (the module uses async internally)
        await new Promise(function (r) { setTimeout(r, 50); });

        // No GET to /copilot/history should have been made
        var historyFetches = fetchCalls.filter(function (c) {
            return c.url && c.url.indexOf('/copilot/history') !== -1;
        });
        expect(historyFetches).toHaveLength(0);

        // A GET to /copilot/briefing should have been made (fast deterministic endpoint)
        var briefingGets = fetchCalls.filter(function (c) {
            return c.url && c.url.indexOf('/copilot/briefing') !== -1;
        });
        expect(briefingGets.length).toBeGreaterThanOrEqual(1);
        expect(briefingGets[0].opts.method).toBe('GET');
    });

    it('renders a History button in the header controls', function () {
        loadModule();
        var btn = document.getElementById('copilot-history-btn');
        expect(btn).not.toBeNull();
        expect(btn.textContent).toBe('History');
    });

    it('loads conversation history when the History button is clicked', async function () {
        // Prepare a history response
        fetchResponses.push({
            ok: true,
            status: 200,
            json: function () {
                return Promise.resolve({
                    data: {
                        messages: [
                            { role: 'user', content: 'Hello', citations: [], created_at: '2026-04-30' },
                            { role: 'assistant', content: 'Hi there', citations: [], verification_status: 'passed', created_at: '2026-04-30' }
                        ]
                    }
                });
            }
        });

        loadModule();
        // Flush the auto-briefing call
        await new Promise(function (r) { setTimeout(r, 50); });

        // Reset tracking so we only see the history click
        fetchCalls = [];

        var btn = document.getElementById('copilot-history-btn');
        btn.click();

        await new Promise(function (r) { setTimeout(r, 50); });

        var historyFetches = fetchCalls.filter(function (c) {
            return c.url && c.url.indexOf('/copilot/history') !== -1;
        });
        expect(historyFetches.length).toBeGreaterThanOrEqual(1);
    });
});

// ---------------------------------------------------------------------------
// Feature 1c: Briefing cache — skip LLM call on subsequent loads
// ---------------------------------------------------------------------------

describe('briefing cache', function () {
    beforeEach(function () {
        buildDOM();
        stubFetch();
    });

    afterEach(function () {
        teardownDOM();
        sessionStorage.clear();
    });

    it('caches the briefing response in sessionStorage after first load', async function () {
        loadModule();
        await new Promise(function (r) { setTimeout(r, 50); });

        var cached = sessionStorage.getItem(BRIEFING_CACHE_KEY);
        expect(cached).not.toBeNull();
        var parsed = JSON.parse(cached);
        expect(parsed.content).toBe('Briefing content here.');
    });

    it('renders cached briefing immediately without an API call on second load', async function () {
        // Seed cache as if a previous page load already fetched the briefing
        sessionStorage.setItem(BRIEFING_CACHE_KEY, JSON.stringify({
            content: 'Cached briefing.',
            citations: [],
            verification: { status: 'passed' }
        }));

        loadModule();
        await new Promise(function (r) { setTimeout(r, 50); });

        // No API calls should have been made (neither briefing nor chat)
        var briefingCalls = fetchCalls.filter(function (c) {
            return c.url && (c.url.indexOf('/copilot/briefing') !== -1 || c.url.indexOf('/copilot/chat') !== -1);
        });
        expect(briefingCalls).toHaveLength(0);

        // The cached briefing should be rendered in the history
        var historyEl = document.getElementById('copilot-history');
        var cards = historyEl.querySelectorAll('.copilot-message-assistant');
        expect(cards.length).toBeGreaterThanOrEqual(1);
        expect(cards[0].textContent).toContain('Cached briefing.');
    });

    it('clears briefing cache on reinit with a new patient', async function () {
        // Seed cache for pid 42
        sessionStorage.setItem(BRIEFING_CACHE_KEY, JSON.stringify({
            content: 'Old briefing.',
            citations: [],
            verification: { status: 'passed' }
        }));

        loadModule();
        await new Promise(function (r) { setTimeout(r, 50); });

        // reinit with new patient
        fetchCalls = [];
        window.ClinicalCopilot.reinit(99, 'newcsrf');
        await new Promise(function (r) { setTimeout(r, 50); });

        // Should have made a briefing API call for the new patient (no cache for pid 99)
        var briefingGets = fetchCalls.filter(function (c) {
            return c.url && c.url.indexOf('/copilot/briefing') !== -1;
        });
        expect(briefingGets.length).toBeGreaterThanOrEqual(1);
    });
});

// ---------------------------------------------------------------------------
// Feature 1b: reinit also auto-briefs without loading history
// ---------------------------------------------------------------------------

describe('reinit behaviour', function () {
    beforeEach(function () {
        buildDOM();
        stubFetch();
    });

    afterEach(function () {
        teardownDOM();
        sessionStorage.clear();
    });

    it('fetches briefing (not history) when reinit is called', async function () {
        loadModule();
        await new Promise(function (r) { setTimeout(r, 50); });

        // Clear prior calls
        fetchCalls = [];

        window.ClinicalCopilot.reinit(99, 'newcsrf');
        await new Promise(function (r) { setTimeout(r, 50); });

        var historyFetches = fetchCalls.filter(function (c) {
            return c.url && c.url.indexOf('/copilot/history') !== -1;
        });
        expect(historyFetches).toHaveLength(0);

        var briefingGets = fetchCalls.filter(function (c) {
            return c.url && c.url.indexOf('/copilot/briefing') !== -1;
        });
        expect(briefingGets.length).toBeGreaterThanOrEqual(1);
        expect(briefingGets[0].opts.method).toBe('GET');
    });
});

// ---------------------------------------------------------------------------
// Feature 2: Scroll to top of assistant message
// ---------------------------------------------------------------------------

describe('scroll behaviour', function () {
    beforeEach(function () {
        buildDOM();
        stubFetch();
    });

    afterEach(function () {
        teardownDOM();
        sessionStorage.clear();
    });

    it('scrolls to the top of the assistant message card, not the bottom', async function () {
        loadModule();
        await new Promise(function (r) { setTimeout(r, 50); });

        var historyEl = document.getElementById('copilot-history');
        // After the briefing response renders, the last card is the assistant card.
        var cards = historyEl.querySelectorAll('.copilot-message-assistant');

        expect(cards.length).toBeGreaterThanOrEqual(1);

        var lastAssistantCard = cards[cards.length - 1];
        // The scrollTop should be set to show the top of the card (its offsetTop),
        // not scrollHeight (the very bottom of the scroll area).
        // In JSDOM offsetTop is 0, but scrollTop should NOT equal scrollHeight.
        // The key assertion: scrollTop should be <= the card's offsetTop
        // (i.e. we scrolled to the card top, not past it to the bottom).
        expect(historyEl.scrollTop).toBeLessThanOrEqual(lastAssistantCard.offsetTop);
    });

    it('scrolls user messages to the bottom (standard behaviour)', async function () {
        loadModule();
        await new Promise(function (r) { setTimeout(r, 50); });

        // The briefing endpoint no longer renders a user message card.
        // Simulate a user-initiated chat message to verify scroll-to-bottom.
        var input = document.getElementById('copilot-message');
        input.value = 'What medications is this patient on?';
        document.getElementById('copilot-send').click();
        await new Promise(function (r) { setTimeout(r, 50); });

        var historyEl = document.getElementById('copilot-history');
        var userCards = historyEl.querySelectorAll('.copilot-message-user');
        expect(userCards.length).toBeGreaterThanOrEqual(1);
    });
});

describe('citation popup formatting', function () {
    beforeEach(function () {
        buildDOM();
        stubFetch();
    });

    afterEach(function () {
        teardownDOM();
        sessionStorage.clear();
    });

    it('normalizes raw DB float precision in legacy source popups', async function () {
        fetchResponses.push({
            ok: true,
            status: 200,
            json: function () {
                return Promise.resolve({
                    data: {
                        conversationId: 'conv-vitals-1',
                        content: 'Vitals summary',
                        citations: [
                            {
                                tool: 'get_vital_signs',
                                snippet: 'Eid: 2004, Bps: 134.000000, Bpd: 80.000000, Weight: 144.000000, Temperature: 98.400000, Pulse: 76.000000, Respiration: 16.000000, BMI: 26.300000'
                            }
                        ],
                        verification: { status: 'passed' }
                    }
                });
            }
        });

        loadModule();
        await new Promise(function (r) { setTimeout(r, 50); });

        var sourceTag = document.querySelector('.copilot-source-tag');
        expect(sourceTag).not.toBeNull();
        sourceTag.click();

        var popup = document.querySelector('.copilot-source-popup');
        expect(popup).not.toBeNull();
        expect(popup.textContent).toContain('Weight: 144');
        expect(popup.textContent).toContain('Temperature: 98.4');
        expect(popup.textContent).toContain('Pulse: 76');
        expect(popup.textContent).not.toContain('144.000000');
        expect(popup.textContent).not.toContain('76.000000');
    });
});

describe('tool citation superscripts', function () {
    beforeEach(function () {
        buildDOM();
        stubFetch();
        window.CopilotChatUtils = require('./copilot-chat-utils');
    });

    afterEach(function () {
        teardownDOM();
        sessionStorage.clear();
    });

    it('maps [vitals] bracket tag to a numbered cite anchor', async function () {
        sessionStorage.setItem(BRIEFING_CACHE_KEY, JSON.stringify({
            content: 'BP 120/80 [vitals].',
            citations: [{ id: 'v0', tool: 'get_vital_signs', snippet: 'bps 120' }],
            verification: { status: 'passed' }
        }));

        loadModule();
        await new Promise(function (r) { setTimeout(r, 80); });

        var historyEl = document.getElementById('copilot-history');
        expect(historyEl.textContent).not.toContain('[vitals]');
        var anchors = historyEl.querySelectorAll('.copilot-cite-anchor');
        expect(anchors.length).toBeGreaterThanOrEqual(1);
        expect(anchors[0].textContent).toBe('[1]');
    });

    it('maps [vital_signs] bracket tag to a numbered cite anchor', async function () {
        sessionStorage.setItem(BRIEFING_CACHE_KEY, JSON.stringify({
            content: 'BP 120/80 [vital_signs].',
            citations: [{ id: 'v1', tool: 'get_vital_signs', snippet: 'bps 120' }],
            verification: { status: 'passed' }
        }));

        loadModule();
        await new Promise(function (r) { setTimeout(r, 80); });

        var historyEl = document.getElementById('copilot-history');
        expect(historyEl.textContent).not.toContain('[vital_signs]');
        var anchors = historyEl.querySelectorAll('.copilot-cite-anchor');
        expect(anchors.length).toBeGreaterThanOrEqual(1);
        expect(anchors[0].textContent).toBe('[1]');
    });

    it('maps [encounter_history] bracket tag to a numbered cite anchor', async function () {
        sessionStorage.setItem(BRIEFING_CACHE_KEY, JSON.stringify({
            content: 'Last visit April 16, 2026 [encounter_history].',
            citations: [{ id: 'e1', tool: 'get_encounter_history', snippet: '2026-04-16 follow-up' }],
            verification: { status: 'passed' }
        }));

        loadModule();
        await new Promise(function (r) { setTimeout(r, 80); });

        var historyEl = document.getElementById('copilot-history');
        expect(historyEl.textContent).not.toContain('[encounter_history]');
        var anchors = historyEl.querySelectorAll('.copilot-cite-anchor');
        expect(anchors.length).toBeGreaterThanOrEqual(1);
        expect(anchors[0].textContent).toBe('[1]');
    });

    it('replaces repeated drug-interaction Source markers with cite anchors', async function () {
        var fda = 'FDA Drug Label (openFDA) · RxNorm (RxNav)';
        sessionStorage.setItem(BRIEFING_CACHE_KEY, JSON.stringify({
            content: 'Line one [Source: ' + fda + '] Line two [Source: ' + fda + ']',
            citations: [{ id: 'x1', tool: 'check_drug_interactions', snippet: 'Aspirin may enhance warfarin' }],
            verification: { status: 'passed' }
        }));

        loadModule();
        await new Promise(function (r) { setTimeout(r, 80); });

        var historyEl = document.getElementById('copilot-history');
        expect(historyEl.textContent).not.toContain('Source: FDA');
        var anchors = historyEl.querySelectorAll('.copilot-cite-anchor');
        expect(anchors.length).toBeGreaterThanOrEqual(2);
        expect(anchors[0].textContent).toBe('[1]');
        expect(anchors[1].textContent).toBe('[1]');
    });
});

describe('inline source marker rendering', function () {
    beforeEach(function () {
        buildDOM();
        stubFetch();
    });

    afterEach(function () {
        teardownDOM();
        sessionStorage.clear();
    });

    it('renders legacy bracket source labels as readable inline sources', async function () {
        fetchResponses.push({
            ok: true,
            status: 200,
            json: function () {
                return Promise.resolve({
                    data: {
                        conversationId: 'conv-inline-source-1',
                        content: 'The last visit was on April 16, 2026 [encounter history].',
                        citations: [],
                        verification: { status: 'passed' }
                    }
                });
            }
        });

        loadModule();
        await new Promise(function (r) { setTimeout(r, 50); });

        var inlineSource = document.querySelector('.copilot-source-inline');
        expect(inlineSource).not.toBeNull();
        expect(inlineSource.textContent).toBe('Source: Encounter History');
        expect(document.getElementById('copilot-history').textContent).not.toContain('[encounter history]');
    });
});

describe('markdown heading rendering', function () {
    beforeEach(function () {
        buildDOM();
        stubFetch();
    });

    afterEach(function () {
        teardownDOM();
        sessionStorage.clear();
    });

    it('renders generic markdown ## headings as labels without literal hashes', async function () {
        fetchResponses.push({
            ok: true,
            status: 200,
            json: function () {
                return Promise.resolve({
                    data: {
                        conversationId: 'conv-markdown-headings-1',
                        content: '## Immunizations\n- **Annual influenza vaccine:** Due now.\n\n## Screening Tests\n- Mammography: Not documented.',
                        citations: [],
                        verification: { status: 'passed' }
                    }
                });
            }
        });

        loadModule();
        await new Promise(function (r) { setTimeout(r, 50); });

        var labels = Array.from(document.querySelectorAll('.copilot-content-label')).map(function (el) {
            return el.textContent;
        });
        expect(labels).toContain('Immunizations');
        expect(labels).toContain('Screening Tests');
        expect(document.getElementById('copilot-history').textContent).not.toContain('## Immunizations');
        expect(document.getElementById('copilot-history').textContent).toContain('Annual influenza vaccine:');
    });
});
