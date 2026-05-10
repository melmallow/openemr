'use strict';

/**
 * Pure display-formatting utilities for the Clinical Co-Pilot chat UI.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * Extract the first entry from citation data, or null.
 * @param {object} citation
 * @returns {object|null}
 */
function firstEntry(citation) {
    if (citation.data && Array.isArray(citation.data.entries) && citation.data.entries.length > 0) {
        return citation.data.entries[0];
    }
    return null;
}

/**
 * Extract date portion (YYYY-MM-DD) from a datetime string.
 * @param {string|null|undefined} dateStr
 * @returns {string}
 */
function dateOnly(dateStr) {
    if (!dateStr || typeof dateStr !== 'string') {
        return '';
    }
    return dateStr.substring(0, 10);
}

/**
 * Join non-empty parts with a separator.
 * @param {Array<string|null|undefined>} parts
 * @param {string} sep
 * @returns {string}
 */
function joinParts(parts, sep) {
    return parts.filter(function (p) { return p != null && p !== ''; }).join(sep);
}

/**
 * Capitalize the first character of a string.
 * Used to normalize clinical data that may be stored in lowercase (e.g. "shellfish" → "Shellfish").
 * @param {string} str
 * @returns {string}
 */
function capitalizeFirst(str) {
    if (!str || typeof str !== 'string') { return str; }
    return str.charAt(0).toUpperCase() + str.slice(1);
}

/** Human-readable source for check_drug_interactions (must match copilot-chat.js footer label). */
var DRUG_INTERACTION_SOURCE_DISPLAY = 'FDA Drug Label (openFDA) · RxNorm (RxNav)';

/**
 * Format a citation object into a human-readable { label, body } shape.
 *
 * @param {object} citation  Citation with id, tool, and data or snippet
 * @returns {{ label: string, body: string }}
 */
function formatCitation(citation) {
    var tool = citation.tool || '';
    var entry = firstEntry(citation);

    switch (tool) {
        case 'get_active_medications':
            return formatMedication(entry, citation);
        case 'get_recent_labs':
            return formatLab(entry);
        case 'get_encounter_history':
            return formatEncounter(entry);
        case 'get_problem_list':
            return formatProblem(entry);
        case 'get_immunizations':
            return formatImmunization(entry);
        case 'get_allergies':
            return formatAllergy(entry);
        case 'get_vital_signs':
            return formatVitals(entry);
        case 'get_patient_demographics':
            return formatDemographics(citation.data);
        case 'get_preventive_care_gaps':
            return formatPreventiveCare(entry);
        case 'check_drug_interactions':
            return {
                label: DRUG_INTERACTION_SOURCE_DISPLAY,
                body: 'Interaction text from FDA-approved labels (openFDA Drug Label API); drug names resolved with RxNorm (NLM RxNav).'
            };
    }

    return {
        label: 'Source \u00b7 ' + tool,
        body: 'Record on file \u2014 click to view details'
    };
}

function formatMedication(entry, citation) {
    if (!entry) {
        var snippet = citation && citation.snippet;
        if (snippet && typeof snippet === 'string') {
            return { label: 'Prescription \u00b7 ' + snippet.split(' ').slice(0, 3).join(' '), body: snippet };
        }
        return { label: 'Prescription', body: 'Medication record on file' };
    }
    var drug = entry.drug || 'Unknown medication';
    var body = joinParts([entry.dosage, entry.route], ' \u00b7 ');
    return {
        label: 'Prescription \u00b7 ' + drug,
        body: body || drug
    };
}

function formatLab(entry) {
    if (!entry) {
        return { label: 'Lab', body: 'Lab result on file' };
    }
    var name = entry.procedure_name || entry.result_text || 'Lab test';
    var valueParts = [entry.result, entry.units];
    if (entry.abnormal && entry.abnormal !== '0' && entry.abnormal !== '') {
        valueParts.push('(abnormal)');
    }
    var body = joinParts(valueParts, ' ');
    var date = dateOnly(entry.date_report);
    if (date) {
        body = joinParts([body, date], ' \u00b7 ');
    }
    return { label: 'Lab \u00b7 ' + name, body: body || name };
}

function formatEncounter(entry) {
    if (!entry) {
        return { label: 'Encounter', body: 'Encounter record on file' };
    }
    var date = dateOnly(entry.date);
    var body = joinParts([entry.reason_title, entry.encounter_type], ' \u00b7 ');
    return {
        label: 'Encounter \u00b7 ' + (date || 'Unknown date'),
        body: body || 'Visit on file'
    };
}

function formatProblem(entry) {
    if (!entry) {
        return { label: 'Problem', body: 'Problem record on file' };
    }
    var title = entry.title || 'Unknown condition';
    var body = joinParts([entry.diagnosis, dateOnly(entry.date)], ' \u00b7 ');
    return { label: 'Problem \u00b7 ' + title, body: body || title };
}

function formatImmunization(entry) {
    if (!entry) {
        return { label: 'Immunization', body: 'Immunization record on file' };
    }
    var name = entry.cvx_code_text || 'Vaccine';
    var date = dateOnly(entry.administered_date);
    return { label: 'Immunization \u00b7 ' + name, body: date || name };
}

function formatAllergy(entry) {
    if (!entry) {
        return { label: 'Allergy', body: 'Allergy record on file' };
    }
    var title = capitalizeFirst(entry.title || 'Unknown allergen');
    var body = capitalizeFirst(entry.reaction_title || title);
    return { label: 'Allergy \u00b7 ' + title, body: body };
}

/**
 * Normalize a raw vital-sign number (e.g. "76.000000") to a clean display string.
 * Whole numbers lose the decimal; values with a meaningful fraction keep 1 place.
 * @param {string|number|null|undefined} value
 * @returns {string}
 */
function formatVitalValue(value) {
    if (value == null || value === '') { return ''; }
    var n = parseFloat(value);
    if (isNaN(n)) { return String(value); }
    var s = n.toFixed(1);
    return s.endsWith('.0') ? String(Math.round(n)) : s;
}

function formatVitals(entry) {
    if (!entry) {
        return { label: 'Vitals', body: 'Vital signs on file' };
    }
    var date = dateOnly(entry.date);
    var parts = [];
    if (entry.bps != null && entry.bpd != null) {
        parts.push('BP ' + formatVitalValue(entry.bps) + '/' + formatVitalValue(entry.bpd));
    }
    if (entry.pulse != null) {
        parts.push('HR ' + formatVitalValue(entry.pulse));
    }
    return {
        label: 'Vitals \u00b7 ' + (date || 'Unknown date'),
        body: joinParts(parts, ' \u00b7 ') || 'Vital signs on file'
    };
}

function formatDemographics(data) {
    if (!data) {
        return { label: 'Patient', body: 'Patient record on file' };
    }
    var name = joinParts([data.fname, data.lname], ' ');
    var body = joinParts([name, data.DOB], ' \u00b7 DOB ');
    return {
        label: 'Patient \u00b7 ' + (name || 'Unknown'),
        body: body || 'Patient record on file'
    };
}

function formatPreventiveCare(entry) {
    if (!entry) {
        return { label: 'Preventive Care', body: 'Preventive care record on file' };
    }
    return {
        label: 'Preventive Care \u00b7 ' + (entry.title || 'Screening'),
        body: entry.title || 'Preventive care record on file'
    };
}

/**
 * Build a standardized verification/citation status line.
 *
 * @param {object|null} verification  Object with { status: 'passed'|'partial'|'failed' }
 * @param {number} citationCount      Number of citations
 * @returns {string}  Formatted status line, or empty string if no verification
 */
function formatStatusLine(verification, citationCount) {
    if (!verification || !verification.status) {
        return '';
    }

    var status = verification.status;
    var noun = citationCount === 1 ? 'source' : 'sources';

    if (status === 'passed') {
        if (citationCount === 0) {
            return '\u2713 Verified \u00b7 no sources on file';
        }
        return '\u2713 Verified \u00b7 ' + citationCount + ' ' + noun;
    }

    if (status === 'partial') {
        return '\u26A0 Partially verified \u00b7 ' + citationCount + ' ' + noun;
    }

    return '\u2717 Verification failed \u00b7 ' + citationCount + ' ' + noun;
}

/**
 * Group structured citations by source_type for the footer display.
 *
 * @param {Array<object>} citations  Array of {source_type, source_id, document_name, ...}
 * @returns {{ documents: Array<object>, guidelines: Array<object> }}
 */
function formatGroupedSources(citations) {
    var documents = [];
    var guidelines = [];
    var seenDocs = {};
    var seenGuides = {};

    for (var i = 0; i < citations.length; i++) {
        var cit = citations[i];
        if (!cit || !cit.source_type) { continue; }

        if (cit.source_type === 'patient_document') {
            var docKey = cit.source_id || '';
            if (docKey && !seenDocs[docKey]) {
                seenDocs[docKey] = true;
                documents.push(cit);
            }
        } else if (cit.source_type === 'guideline') {
            var guideKey = cit.source_id || '';
            if (guideKey && !seenGuides[guideKey]) {
                seenGuides[guideKey] = true;
                guidelines.push(cit);
            }
        }
    }

    return { documents: documents, guidelines: guidelines };
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { formatCitation: formatCitation, formatStatusLine: formatStatusLine, formatGroupedSources: formatGroupedSources, formatVitalValue: formatVitalValue };
} else if (typeof window !== 'undefined') {
    window.CopilotChatUtils = { formatCitation: formatCitation, formatStatusLine: formatStatusLine, formatGroupedSources: formatGroupedSources, formatVitalValue: formatVitalValue };
}
