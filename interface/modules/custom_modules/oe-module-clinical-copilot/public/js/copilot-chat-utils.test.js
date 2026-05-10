'use strict';

var utils = require('./copilot-chat-utils');
var formatCitation = utils.formatCitation;
var formatStatusLine = utils.formatStatusLine;

// ============================================================
// Fix 1: formatCitation — human-readable label + body
// ============================================================

describe('formatCitation', function () {
    // --- Medication / Prescription ---
    it('formats a medication citation with drug, dose, and route', function () {
        var citation = {
            id: 'tool_1',
            tool: 'get_active_medications',
            data: {
                entries: [
                    { drug: 'aspirin 81mg tablet', dosage: '81mg', route: 'oral', source: 'prescriptions' }
                ]
            }
        };
        var result = formatCitation(citation);
        expect(result.label).toBe('Prescription \u00b7 aspirin 81mg tablet');
        expect(result.body).toContain('81mg');
        expect(result.body).toContain('oral');
    });

    it('formats a medication citation with minimal fields', function () {
        var citation = {
            id: 'tool_1',
            tool: 'get_active_medications',
            data: {
                entries: [{ drug: 'lisinopril', source: 'prescriptions' }]
            }
        };
        var result = formatCitation(citation);
        expect(result.label).toBe('Prescription \u00b7 lisinopril');
        expect(result.body).not.toContain('undefined');
        expect(result.body).not.toContain('null');
    });

    it('formats a medication citation from lists source', function () {
        var citation = {
            id: 'tool_2',
            tool: 'get_active_medications',
            data: {
                entries: [{ drug: 'metformin 500mg', source: 'lists', dosage: '500mg', route: 'oral' }]
            }
        };
        var result = formatCitation(citation);
        expect(result.label).toBe('Prescription \u00b7 metformin 500mg');
    });

    it('handles medication with multiple entries by using first entry', function () {
        var citation = {
            id: 'tool_1',
            tool: 'get_active_medications',
            data: {
                entries: [
                    { drug: 'aspirin 81mg', dosage: '81mg', route: 'oral', source: 'prescriptions' },
                    { drug: 'lisinopril 10mg', dosage: '10mg', route: 'oral', source: 'prescriptions' }
                ]
            }
        };
        var result = formatCitation(citation);
        expect(result.label).toContain('aspirin');
    });

    // --- Lab Result ---
    it('formats a lab result citation with value, unit, and date', function () {
        var citation = {
            id: 'lab_1',
            tool: 'get_recent_labs',
            data: {
                entries: [
                    { procedure_name: 'Hemoglobin A1c', result: '7.8', units: '%', date_report: '2026-03-15', abnormal: '1' }
                ]
            }
        };
        var result = formatCitation(citation);
        expect(result.label).toBe('Lab \u00b7 Hemoglobin A1c');
        expect(result.body).toContain('7.8');
        expect(result.body).toContain('%');
        expect(result.body).toContain('2026-03-15');
    });

    it('formats a lab citation without abnormal flag', function () {
        var citation = {
            id: 'lab_2',
            tool: 'get_recent_labs',
            data: {
                entries: [
                    { procedure_name: 'Glucose', result: '95', units: 'mg/dL', date_report: '2026-03-10' }
                ]
            }
        };
        var result = formatCitation(citation);
        expect(result.label).toBe('Lab \u00b7 Glucose');
        expect(result.body).not.toContain('abnormal');
    });

    it('shows abnormal flag when present', function () {
        var citation = {
            id: 'lab_3',
            tool: 'get_recent_labs',
            data: {
                entries: [
                    { procedure_name: 'Potassium', result: '5.9', units: 'mEq/L', date_report: '2026-03-10', abnormal: 'high' }
                ]
            }
        };
        var result = formatCitation(citation);
        expect(result.body).toContain('abnormal');
    });

    // --- Encounter / Visit Note ---
    it('formats an encounter citation with date and reason', function () {
        var citation = {
            id: 'enc_1',
            tool: 'get_encounter_history',
            data: {
                entries: [
                    { date: '2026-02-20 09:00:00', reason_title: 'Annual physical' }
                ]
            }
        };
        var result = formatCitation(citation);
        expect(result.label).toBe('Encounter \u00b7 2026-02-20');
        expect(result.body).toContain('Annual physical');
    });

    it('formats an encounter citation without reason_title', function () {
        var citation = {
            id: 'enc_2',
            tool: 'get_encounter_history',
            data: {
                entries: [{ date: '2026-01-15 14:30:00' }]
            }
        };
        var result = formatCitation(citation);
        expect(result.label).toBe('Encounter \u00b7 2026-01-15');
        expect(result.body).not.toContain('undefined');
    });

    // --- Problem List ---
    it('formats a problem list citation with title', function () {
        var citation = {
            id: 'prob_1',
            tool: 'get_problem_list',
            data: {
                entries: [
                    { title: 'Type 2 diabetes mellitus', diagnosis: 'E11.9', date: '2024-06-01' }
                ]
            }
        };
        var result = formatCitation(citation);
        expect(result.label).toBe('Problem \u00b7 Type 2 diabetes mellitus');
    });

    // --- Immunization ---
    it('formats an immunization citation with vaccine name and date', function () {
        var citation = {
            id: 'imm_1',
            tool: 'get_immunizations',
            data: {
                entries: [
                    { cvx_code_text: 'Influenza vaccine', administered_date: '2025-10-01T10:00:00Z' }
                ]
            }
        };
        var result = formatCitation(citation);
        expect(result.label).toBe('Immunization \u00b7 Influenza vaccine');
        expect(result.body).toContain('2025-10-01');
    });

    // --- Allergy ---
    it('formats an allergy citation with title and reaction', function () {
        var citation = {
            id: 'alg_1',
            tool: 'get_allergies',
            data: {
                entries: [
                    { title: 'Penicillin', reaction_title: 'Hives' }
                ]
            }
        };
        var result = formatCitation(citation);
        expect(result.label).toBe('Allergy \u00b7 Penicillin');
        expect(result.body).toContain('Hives');
    });

    it('capitalizes a lowercase allergy title', function () {
        var citation = {
            id: 'alg_2',
            tool: 'get_allergies',
            data: {
                entries: [
                    { title: 'shellfish', reaction_title: 'hives' }
                ]
            }
        };
        var result = formatCitation(citation);
        expect(result.label).toBe('Allergy \u00b7 Shellfish');
        expect(result.body).toBe('Hives');
    });

    // --- Vital Signs ---
    it('formats a vital signs citation with date', function () {
        var citation = {
            id: 'vs_1',
            tool: 'get_vital_signs',
            data: {
                entries: [
                    { date: '2026-03-20 08:00:00', bps: 120, bpd: 80, pulse: 72 }
                ]
            }
        };
        var result = formatCitation(citation);
        expect(result.label).toBe('Vitals \u00b7 2026-03-20');
    });

    it('strips excess decimal places from raw DB float vital values', function () {
        var citation = {
            id: 'vs_2',
            tool: 'get_vital_signs',
            data: {
                entries: [
                    { date: '2026-03-20 08:00:00', bps: '120.000000', bpd: '80.000000', pulse: '76.000000' }
                ]
            }
        };
        var result = formatCitation(citation);
        expect(result.body).toContain('BP 120/80');
        expect(result.body).toContain('HR 76');
        expect(result.body).not.toContain('76.000000');
    });

    it('preserves meaningful decimal places in vital values', function () {
        var citation = {
            id: 'vs_3',
            tool: 'get_vital_signs',
            data: {
                entries: [
                    { date: '2026-03-20 08:00:00', bps: '118.500000', bpd: '78.000000', pulse: '72.000000' }
                ]
            }
        };
        var result = formatCitation(citation);
        expect(result.body).toContain('BP 118.5/78');
    });

    // --- Patient Demographics ---
    it('formats a patient demographics citation', function () {
        var citation = {
            id: 'pt_1',
            tool: 'get_patient_demographics',
            data: { fname: 'Jane', lname: 'Doe', DOB: '1980-05-14' }
        };
        var result = formatCitation(citation);
        expect(result.label).toBe('Patient \u00b7 Jane Doe');
    });

    // --- Preventive Care ---
    it('formats a preventive care citation', function () {
        var citation = {
            id: 'pc_1',
            tool: 'get_preventive_care_gaps',
            data: { entries: [{ title: 'Colonoscopy screening' }] }
        };
        var result = formatCitation(citation);
        expect(result.label).toContain('Preventive Care');
    });

    // --- Drug Interaction ---
    it('formats a drug interaction citation', function () {
        var citation = {
            id: 'di_1',
            tool: 'check_drug_interactions',
            data: { interactions: [] }
        };
        var result = formatCitation(citation);
        expect(result.label).toContain('FDA Drug Label');
        expect(result.label).toContain('RxNorm');
    });

    // --- Unknown / fallback ---
    it('shows safe fallback for unknown tool type', function () {
        var citation = {
            id: 'x_1',
            tool: 'some_unknown_tool',
            data: { foo: 'bar', secret: 'stuff' }
        };
        var result = formatCitation(citation);
        expect(result.label).toBe('Source \u00b7 some_unknown_tool');
        expect(result.body).toBe('Record on file \u2014 click to view details');
        // Must NOT contain raw JSON
        expect(result.body).not.toContain('{');
        expect(result.body).not.toContain('bar');
    });

    // --- Snippet-only citation (from SourceAttributionChecker) ---
    it('handles snippet-only citation without data', function () {
        var citation = {
            id: 'rx_tool_01',
            tool: 'get_active_medications',
            snippet: 'aspirin 81mg tablet oral daily'
        };
        var result = formatCitation(citation);
        expect(result.label).toContain('Prescription');
        // Should not show raw JSON
        expect(result.body).not.toContain('{');
    });

    // --- No raw JSON ever ---
    it('never renders raw JSON in the body for any citation with data', function () {
        var tools = [
            'get_active_medications', 'get_recent_labs', 'get_encounter_history',
            'get_problem_list', 'get_immunizations', 'get_allergies',
            'get_vital_signs', 'get_patient_demographics'
        ];
        tools.forEach(function (tool) {
            var citation = { id: 'test', tool: tool, data: { entries: [{ key: 'value' }] } };
            var result = formatCitation(citation);
            expect(result.body).not.toMatch(/^\s*[\[{]/);
        });
    });

    // --- No det_X IDs in label ---
    it('never shows the raw citation id in the label', function () {
        var citation = {
            id: 'det_1',
            tool: 'get_active_medications',
            data: { entries: [{ drug: 'aspirin', source: 'prescriptions' }] }
        };
        var result = formatCitation(citation);
        expect(result.label).not.toContain('det_1');
    });
});

// ============================================================
// Fix 2: formatStatusLine — consistent verification display
// ============================================================

describe('formatStatusLine', function () {
    it('shows verified with singular source count', function () {
        var result = formatStatusLine({ status: 'passed' }, 1);
        expect(result).toBe('\u2713 Verified \u00b7 1 source');
    });

    it('shows verified with plural source count', function () {
        var result = formatStatusLine({ status: 'passed' }, 11);
        expect(result).toBe('\u2713 Verified \u00b7 11 sources');
    });

    it('shows verified with zero sources', function () {
        var result = formatStatusLine({ status: 'passed' }, 0);
        expect(result).toBe('\u2713 Verified \u00b7 no sources on file');
    });

    it('shows failure status', function () {
        var result = formatStatusLine({ status: 'failed' }, 0);
        expect(result).toBe('\u2717 Verification failed \u00b7 0 sources');
    });

    it('shows failure status with sources', function () {
        var result = formatStatusLine({ status: 'failed' }, 3);
        expect(result).toBe('\u2717 Verification failed \u00b7 3 sources');
    });

    it('shows partial verification status', function () {
        var result = formatStatusLine({ status: 'partial' }, 2);
        expect(result).toBe('\u26A0 Partially verified \u00b7 2 sources');
    });

    it('returns empty string when verification is null', function () {
        var result = formatStatusLine(null, 5);
        expect(result).toBe('');
    });

    it('returns empty string when verification has no status', function () {
        var result = formatStatusLine({}, 5);
        expect(result).toBe('');
    });

    it('never uses old "Verification: passed" format', function () {
        var result = formatStatusLine({ status: 'passed' }, 5);
        expect(result).not.toContain('Verification:');
        expect(result).not.toContain('Citations:');
        expect(result).not.toContain('verified)');
    });

    it('never uses pipe-separated format', function () {
        var result = formatStatusLine({ status: 'passed' }, 1);
        expect(result).not.toContain('|');
    });

    it('handles 2 sources correctly (plural)', function () {
        var result = formatStatusLine({ status: 'passed' }, 2);
        expect(result).toBe('\u2713 Verified \u00b7 2 sources');
    });
});
