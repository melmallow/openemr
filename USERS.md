# Target User & Use Cases — Clinical Co-Pilot

## Target User: Primary Care Physician in an Outpatient Clinic

**Dr. Sarah Mitchell** is a primary care physician at a multi-provider outpatient clinic running OpenEMR. She sees ~20 patients per day in 15-minute appointment slots, with a mix of chronic disease management (diabetes, hypertension, COPD), acute visits (infections, injuries, pain), and preventive care (annual wellness exams, immunization catch-ups). She has a panel of ~1,800 active patients.

### Why This User

Primary care physicians represent one of the most common user types for OpenEMR, and its default configuration is built around general primary care workflows. Dr. Mitchell's workflow is where the 90-second context problem described in the case study is most acute: she is context-switching between completely different patients every 15 minutes, each with a unique history spanning years of visits, and she must recall what matters *right now* without scanning pages of chart data.

### Daily Workflow

| Time | Activity | Pain Point |
|------|----------|------------|
| 7:45 AM | Arrives, opens schedule for the day | 20 patients — no way to pre-review all charts |
| 8:00–8:15 | **Patient 1** — diabetes follow-up | Must find: last A1c, current meds, last visit notes, any ER visits since then |
| 8:15–8:17 | **Transition** — walks to next room | 90 seconds. Glances at next patient's name on schedule. |
| 8:17–8:32 | **Patient 2** — new knee pain | Must find: surgical history, current meds (interactions?), imaging on file |
| ... | 18 more patients | Same context-switch pressure, every 15 minutes |
| 12:00 PM | Lunch — chart catch-up | Reviews labs that came in, signs off on results, refill requests |
| 1:00–5:00 PM | Afternoon patients | Same pattern, fatigue compounds the problem |
| 5:00–6:30 PM | "Pajama time" — finish charting | Completing notes from memory, hours after the visit |

### What She Does in Those 90 Seconds Today

1. Opens patient chart in OpenEMR
2. Scans the patient summary page — demographics, problem list, medication list
3. Clicks into "Encounters" to find the last visit note — reads the assessment/plan
4. Clicks into "Labs" to check if any results came in since last visit
5. Mentally assembles: *What changed? What's due? What should I ask about?*

This takes 2–4 minutes when done properly. In practice, she skips steps or relies on the patient to remind her — which means missed lab results, forgotten medication changes, and preventive care gaps.

---

## Use Cases

### Use Case 1: Pre-Visit Patient Briefing

**Trigger**: Dr. Mitchell opens a patient's chart between appointments (or asks the co-pilot "brief me on this patient").

**What the agent does**:
- Surfaces the patient's active problem list with most recent relevant data for each condition (e.g., "Type 2 Diabetes — last A1c: 7.8% on 2026-03-15, on Metformin 1000mg BID")
- Lists current medications with any recent changes (new, stopped, dose adjusted)
- Flags anything that changed since the last encounter: new lab results, ER visits, specialist notes, medication refill requests
- Highlights overdue preventive care: immunizations, cancer screenings, annual labs
- States the reason for today's visit (from the appointment scheduling data)

**What the agent does NOT do**:
- Diagnose the patient
- Recommend treatment changes
- Summarize the patient's entire history — only what's relevant to today

**Why an agent, not a dashboard**: A static dashboard shows the same layout for every patient regardless of what matters today. A 35-year-old coming in for a sore throat and a 68-year-old with uncontrolled diabetes need completely different information surfaced. The agent synthesizes and prioritizes — it tells Dr. Mitchell "A1c trending up over 3 readings, current regimen unchanged for 8 months" instead of making her find and compare three lab results across three encounter dates. A dashboard presents data; the agent presents *the story*.

---

### Use Case 2: Medication Reconciliation & Interaction Check

**Trigger**: Dr. Mitchell asks "What medications is this patient on?" or "Are there any interactions with [drug]?" during an encounter.

**What the agent does**:
- Returns the complete, deduplicated active medication list (merging `prescriptions` and `lists` tables — see AUDIT.md §4.2)
- For each medication: drug name, dose, route, frequency, prescribing provider, start date
- Flags potential issues: duplicate therapeutic classes, medications without an active indication on the problem list, medications that may need dose adjustment based on recent labs (e.g., metformin + declining eGFR)
- When asked about a specific drug interaction: checks against the current medication list and reports known interactions with source attribution

**What the agent does NOT do**:
- Prescribe or modify prescriptions
- Override clinical judgment — flags are informational, not blocking
- Provide drug information unrelated to this patient's specific medications

**Why an agent, not a sorted list**: The medication list in OpenEMR is a flat table. It doesn't tell you that the patient is on two ACE inhibitors prescribed by different providers (a reconciliation error), or that their potassium-sparing diuretic was prescribed before their latest K+ lab came back high. The agent connects medications to the patient's current clinical state — something a list cannot do. Multi-turn conversation lets Dr. Mitchell drill in: "When was the lisinopril started?" → "Was there a creatinine check after?" → "What was the value?"

---

### Use Case 3: Lab Result Interpretation in Context

**Trigger**: Dr. Mitchell asks "What are the latest labs?" or "Show me the A1c trend" or "Any abnormal results?"

**What the agent does**:
- Returns recent lab results with reference ranges and flags (high/low/critical)
- Places results in clinical context: "Creatinine 1.8 mg/dL (H) — up from 1.4 three months ago. Patient is on Metformin and Lisinopril. eGFR has declined from 52 to 38."
- Shows trends when asked: "A1c over the last year: 7.2 → 7.5 → 7.8 — trending up"
- Identifies results that haven't been reviewed/acknowledged by the provider

**What the agent does NOT do**:
- Interpret results as diagnoses ("you have kidney disease")
- Recommend medication changes based on lab values
- Replace the provider's clinical assessment

**Why an agent, not a better chart view**: Lab results in OpenEMR are stored across `procedure_order`, `procedure_report`, and `procedure_result` tables with LOINC coding. A chart view can show the numbers, but it can't tell Dr. Mitchell *why this result matters for this patient right now*. The agent connects a rising creatinine to the patient's current medications and problem list. The multi-turn interaction lets her ask follow-up questions ("When was the last renal panel?" or "What was the baseline creatinine?") without navigating away from the encounter.

---

### Use Case 4: Visit History Quick Recall

**Trigger**: Dr. Mitchell asks "When was the last visit?" or "What did we discuss last time?" or "Has this patient been seen in the ER?"

**What the agent does**:
- Summarizes the most recent encounter: date, provider, chief complaint, key assessment/plan items
- If asked about a specific topic: searches past encounter notes for relevant mentions (e.g., "When did we last discuss their blood pressure?")
- Surfaces encounters from other providers in the practice for the same patient
- Identifies gaps: "Last visit was 14 months ago — patient missed their 6-month follow-up"

**What the agent does NOT do**:
- Summarize every encounter — only what's asked for or what's changed
- Provide encounter data for patients outside Dr. Mitchell's authorized access

**Why an agent, not a timeline view**: OpenEMR has an encounter list, but encounter notes are dense, unstructured text (SOAP notes in free text fields). Scanning three encounter notes to find what was discussed about blood pressure requires opening each note and reading through it. The agent can search across encounters and extract the relevant information in seconds. The conversational interface lets Dr. Mitchell ask progressively specific questions without knowing exactly which encounter or date to look at.

---

### Use Case 5: Preventive Care Gap Identification

**Trigger**: Dr. Mitchell asks "What's due for this patient?" or the agent proactively includes gaps in the pre-visit briefing (Use Case 1).

**What the agent does**:
- Checks patient age, sex, and problem list against standard preventive care guidelines
- Identifies overdue items: immunizations (flu, pneumococcal, shingles, COVID), cancer screenings (colonoscopy, mammogram, Pap smear), annual labs (lipid panel, A1c for diabetics, renal panel for CKD patients)
- States what's due and when it was last done: "Colonoscopy — last performed 2016-03-22 (10 years ago). Due now per USPSTF guidelines for age 55."
- Flags immunization gaps from the `immunizations` table against CDC schedules

**What the agent does NOT do**:
- Order tests or immunizations
- Override clinical judgment on screening intervals
- Apply guidelines outside its verified rule set

**Why an agent, not a clinical decision support alert**: Traditional CDS fires alerts at the point of ordering — too late. By the time Dr. Mitchell is writing orders, the visit is almost over. The agent surfaces gaps *before or at the start of the visit*, when there's still time to discuss with the patient and work it into the visit plan. And unlike a banner alert that says "colonoscopy overdue" with no context, the agent can answer "when was the last one?" and "does the patient have any contraindications?" in the same conversation.

---

### Use Case 6: Vital Signs & Chronic Disease Trend Review

**Trigger**: Dr. Mitchell asks "How has the blood pressure been tracking?" or "Show me the weight trend over the last year" or "Has the BMI changed since we started the medication?"

**What the agent does**:
- Pulls vital sign readings across all encounters and presents them as a longitudinal series: "BP readings over 12 months: 148/94 → 145/92 → 142/90 → 138/88 — gradual improvement"
- Contextualizes the trend against the patient's current medications and any dose changes in the same period: "Amlodipine added January 2026 — BP has trended down in the two readings since"
- Surfaces the most recent reading alongside the patient's target range for the relevant condition (e.g., <130/80 for a diabetic patient per ADA guidelines)
- Flags when a trend is moving in the wrong direction despite an active treatment

**What the agent does NOT do**:
- Attribute causality — the agent states the timeline, not why the trend occurred
- Recommend medication changes based on the trend
- Replace the provider's clinical interpretation of the data

**Why an agent, not a vitals flowsheet**: OpenEMR's vitals flowsheet shows a table of readings, but it has no awareness of what medications the patient was on at each measurement, what the clinical target is for this specific patient, or whether the trend represents improvement or deterioration against that target. Dr. Mitchell would have to cross-reference the medication list, look up the guideline target for this patient's risk profile, and manually compare the readings. The agent connects all three in a single response. Multi-turn lets her follow up: "When was the lisinopril increased?" → "What was the BP at the next visit after that?"

**Performance Targets**:

| Metric | Target | Rationale |
|--------|--------|-----------|
| Response latency (p95) | < 3 seconds | Often requested during the visit transition — speed matters |
| Reading accuracy | 100% | Vitals must be reported exactly as stored; no rounding or silent averaging |
| Outlier surfacing | Any reading >2 SD from patient's own mean flagged explicitly | A single dramatically abnormal reading can be the most important data point |
| Gap disclosure | Required when readings span >6 months apart | A trend across a multi-year gap is misleading without disclosure |

**Edge Cases**:

- Requested vital type was never measured — patient has BP and HR on file but weight was never recorded; agent must distinguish "no vitals" from "this specific vital not captured" and not conflate them
- Single outlier amid otherwise stable readings — one dramatically elevated reading surrounded by normal values; agent must surface it explicitly rather than averaging it away or burying it in a trend summary
- Trend with a long gap — only two readings exist, separated by 3+ years; agent must flag that a meaningful trend cannot be drawn across the gap rather than presenting the comparison as if it were continuous data

---

### Use Case 7: Allergy & Contraindication Check Before Prescribing

**Trigger**: Dr. Mitchell is about to prescribe a new medication mid-visit and asks "Any allergies I should know about?" or "Is this patient allergic to penicillin?" or "Is there anything in the allergy list that's relevant to sulfa drugs?"

**What the agent does**:
- Returns the complete allergy list with reaction type, severity, and date documented: "Penicillin — anaphylaxis (severe) — documented 2019-04-11"
- When asked about a specific drug or drug class: checks whether the patient has a documented allergy to that drug or a related class (e.g., cephalosporin cross-reactivity with penicillin allergy)
- Cross-references the allergy list against the active medication list to surface any existing medications that share a class with a documented allergen — a potential reconciliation gap
- Flags allergies that were documented without a reaction type, which may indicate an intolerance rather than a true allergy

**What the agent does NOT do**:
- Make prescribing decisions or block orders — flags are informational
- Provide exhaustive drug interaction data beyond what is in the patient's chart
- Replace a full pharmacist review for high-risk prescribing scenarios

**Why an agent, not an allergy banner**: OpenEMR displays a static allergy banner at the top of the chart, but it is a flat list with no clinical reasoning. It cannot tell Dr. Mitchell whether a penicillin allergy is relevant to the amoxicillin she is considering, whether the documented reaction was anaphylaxis or a rash (which changes the clinical calculus entirely), or whether a current medication in the patient's list already shares a class with a documented allergen. The agent surfaces the right information for the prescribing decision in front of her — not a generic list she has memorized from the banner.

**Performance Targets**:

| Metric | Target | Rationale |
|--------|--------|-----------|
| Response latency (p95) | < 2 seconds | Prescribing decisions happen in real-time mid-visit; any lag breaks the workflow |
| Allergy recall completeness | 100% | Missing a documented allergy is a patient safety failure — no tolerance for false negatives |
| Incomplete record flagging | 100% of allergies missing reaction type must be flagged | An intolerance and anaphylaxis carry entirely different clinical weight |
| Out-of-scope data | 0% — no data from other patients may appear in the response | Allergy queries must be strictly scoped to the open chart |

**Edge Cases**:

- No allergies documented (NKDA) — agent must confirm the list is empty and explicitly note that an empty allergy list should be verified verbally with the patient, not assumed to be complete
- Allergy documented without reaction type or severity — agent must flag the incomplete record and decline to characterize severity rather than assuming the worst or best case; clinician should confirm with the patient before prescribing

---

## User Permissions & Access Boundaries

Dr. Mitchell should only be able to query data for:
- Patients she is the primary provider for (`patient_data.providerID`)
- Patients she has an active encounter with (checked via `form_encounter` + ACL)
- Data within her ACL scope (`patients/demo`, `patients/med`, `patients/lab`, `encounters/notes`)

The agent must enforce these boundaries on every request. If Dr. Mitchell asks about a patient assigned to another provider and she has no encounter relationship, the agent must refuse and log the attempt.

---

## Out of Scope (Explicit Non-Goals)

These are things the agent will **not** do, by design:

- **Clinical decision-making**: The agent surfaces data and connections. It does not diagnose, prescribe, or recommend treatment plans.
- **Documentation generation**: The agent does not write encounter notes, though this could be a future extension.
- **Patient-facing interaction**: The agent is for the provider only. Patient portal integration is out of scope.
- **Billing/coding assistance**: The agent does not suggest billing codes or handle claims.
- **Cross-system data**: The agent only accesses data within OpenEMR. External HIE or health system integrations are out of scope.
