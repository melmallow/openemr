-- =============================================================================
-- Clinical Co-Pilot Development Seed Data
-- =============================================================================
--
-- Populates realistic clinical data for 7 patients to exercise all copilot
-- tool calls (demographics, medications, problems, allergies, labs, vitals,
-- encounters, immunizations, preventive care gaps) and the Domain Rules Engine.
--
-- IMPORTANT: Run AFTER the core OpenEMR schema is loaded. This script uses
-- PIDs 100–106 and encounter numbers 2000–2034 to avoid collisions with
-- existing example_patient_data.sql (PIDs 1–41).
--
-- Dependencies (tables must exist):
--   patient_data, lists, prescriptions, form_encounter, form_vitals,
--   forms, immunizations, procedure_order, procedure_report,
--   procedure_result, procedure_order_code
--
-- UUIDs are generated inline via UNHEX(REPLACE(UUID(),'-','')) so that
-- services that look up by uuid work correctly in the dev environment.
--
-- To load:
--   mysql -u openemr -p openemr < seed-clinical-copilot.sql
--   -- or from docker/development-easy/:
--   docker compose exec -T mariadb mysql -u openemr -popenemr openemr \
--     < ../../interface/modules/custom_modules/oe-module-clinical-copilot/sql/seed-clinical-copilot.sql
-- =============================================================================

SET @today = CURDATE();

-- =============================================================================
-- PATIENTS
-- =============================================================================
-- PID 100: Margaret Chen, 72F — Complex: T2DM, CKD3, HTN, hyperlipidemia,
--          warfarin+aspirin interaction, critical K+ 6.7
-- PID 101: James Washington, 55M — Moderate: HTN, hyperlipidemia, prediabetes,
--          elevated BP, overdue colonoscopy
-- PID 102: Sarah Martinez, 38F — Healthy: minimal meds, NKDA, overdue flu
-- PID 103: Robert Kim, 67M — COPD, hypothyroidism, depression, multiple meds,
--          overdue pneumococcal/shingles vaccines
-- PID 104: Dorothy Williams, 78F — CHF, A-fib, T2DM, high A1c 9.8
-- PID 105: Ahmed Hassan, 52M — Incomplete data: missing allergies, sparse labs
-- PID 106: Linda Okafor, 63F — HTN, hypothyroidism, osteoporosis, overdue
--          mammogram and DEXA scan
-- =============================================================================

INSERT INTO `patient_data`
(`title`,`language`,`fname`,`lname`,`mname`,`DOB`,`street`,`postal_code`,`city`,`state`,
 `phone_home`,`phone_cell`,`sex`,`email`,`race`,`ethnicity`,`status`,
 `providerID`,`financial_review`,`pubpid`,`pid`,`uuid`,`date`)
VALUES
('Mrs.','english','Margaret','Chen','L.','1953-09-14','482 Elm Street','94110','San Francisco','CA',
 '(415) 555-0142','(415) 555-0198','Female','mchen@example.com','asian','not_hispanic_or_latino','married',
 1,DATE_SUB(@today, INTERVAL 6 MONTH),'100',100,UNHEX(REPLACE(UUID(),'-','')),'2024-03-15 09:30:00'),

('Mr.','english','James','Washington','T.','1970-11-22','1205 Oak Boulevard','30312','Atlanta','GA',
 '(404) 555-0233','(404) 555-0277','Male','jwashington@example.com','african_american','not_hispanic_or_latino','married',
 1,DATE_SUB(@today, INTERVAL 3 MONTH),'101',101,UNHEX(REPLACE(UUID(),'-','')),'2024-06-10 14:15:00'),

('Ms.','english','Sarah','Martinez','','1987-07-03','88 Pine Lane','78701','Austin','TX',
 '(512) 555-0311','(512) 555-0345','Female','smartinez@example.com','white','hispanic_or_latino','single',
 1,DATE_SUB(@today, INTERVAL 12 MONTH),'102',102,UNHEX(REPLACE(UUID(),'-','')),'2025-01-20 11:00:00'),

('Mr.','english','Robert','Kim','J.','1958-04-18','3300 Maple Drive','98103','Seattle','WA',
 '(206) 555-0422','(206) 555-0456','Male','rkim@example.com','asian','not_hispanic_or_latino','divorced',
 1,DATE_SUB(@today, INTERVAL 4 MONTH),'103',103,UNHEX(REPLACE(UUID(),'-','')),'2024-01-05 08:45:00'),

('Mrs.','english','Dorothy','Williams','M.','1947-12-30','560 Birch Court','60614','Chicago','IL',
 '(312) 555-0534','(312) 555-0578','Female','dwilliams@example.com','african_american','not_hispanic_or_latino','widowed',
 1,DATE_SUB(@today, INTERVAL 2 MONTH),'104',104,UNHEX(REPLACE(UUID(),'-','')),'2023-09-12 10:30:00'),

('Mr.','english','Ahmed','Hassan','','1973-06-15','','','','',
 '','(718) 555-0612','Male','','','','',
 NULL,NULL,'105',105,UNHEX(REPLACE(UUID(),'-','')),'2025-11-01 16:00:00'),

('Mrs.','english','Linda','Okafor','A.','1962-08-27','1422 Walnut Street','19103','Philadelphia','PA',
 '(215) 555-0744','(215) 555-0789','Female','lokafor@example.com','african_american','not_hispanic_or_latino','married',
 1,DATE_SUB(@today, INTERVAL 5 MONTH),'106',106,UNHEX(REPLACE(UUID(),'-','')),'2024-02-28 13:20:00');


-- =============================================================================
-- ENCOUNTERS  (form_encounter)
-- =============================================================================
-- Mix of follow-up, acute, and annual wellness visits across 12–18 months.
-- encounter numbers 2000–2034 to avoid collisions.
-- =============================================================================

INSERT INTO `form_encounter`
(`date`,`pid`,`encounter`,`facility_id`,`provider_id`,`reason`,`pc_catid`,`uuid`)
VALUES
-- Margaret Chen (100) — 5 encounters
(DATE_SUB(@today, INTERVAL 14 MONTH),100,2000,3,1,'Annual wellness exam',5,UNHEX(REPLACE(UUID(),'-',''))),
(DATE_SUB(@today, INTERVAL 10 MONTH),100,2001,3,1,'CKD follow-up, labs review',9,UNHEX(REPLACE(UUID(),'-',''))),
(DATE_SUB(@today, INTERVAL 6 MONTH), 100,2002,3,1,'Diabetes management follow-up',9,UNHEX(REPLACE(UUID(),'-',''))),
(DATE_SUB(@today, INTERVAL 3 MONTH), 100,2003,3,1,'Acute visit: dizziness, INR check',9,UNHEX(REPLACE(UUID(),'-',''))),
(DATE_SUB(@today, INTERVAL 2 WEEK),  100,2004,3,1,'Follow-up: potassium recheck',9,UNHEX(REPLACE(UUID(),'-',''))),

-- James Washington (101) — 4 encounters
(DATE_SUB(@today, INTERVAL 16 MONTH),101,2005,3,1,'Annual wellness exam',5,UNHEX(REPLACE(UUID(),'-',''))),
(DATE_SUB(@today, INTERVAL 11 MONTH),101,2006,3,1,'Hypertension follow-up',9,UNHEX(REPLACE(UUID(),'-',''))),
(DATE_SUB(@today, INTERVAL 5 MONTH), 101,2007,3,1,'Lipid panel review, BP recheck',9,UNHEX(REPLACE(UUID(),'-',''))),
(DATE_SUB(@today, INTERVAL 1 MONTH), 101,2008,3,1,'Acute visit: headache, elevated BP',9,UNHEX(REPLACE(UUID(),'-',''))),

-- Sarah Martinez (102) — 3 encounters
(DATE_SUB(@today, INTERVAL 14 MONTH),102,2009,3,1,'Annual wellness exam',5,UNHEX(REPLACE(UUID(),'-',''))),
(DATE_SUB(@today, INTERVAL 8 MONTH), 102,2010,3,1,'Acute visit: upper respiratory infection',9,UNHEX(REPLACE(UUID(),'-',''))),
(DATE_SUB(@today, INTERVAL 2 MONTH), 102,2011,3,1,'Follow-up: birth control refill',9,UNHEX(REPLACE(UUID(),'-',''))),

-- Robert Kim (103) — 5 encounters
(DATE_SUB(@today, INTERVAL 15 MONTH),103,2012,3,1,'Annual wellness exam',5,UNHEX(REPLACE(UUID(),'-',''))),
(DATE_SUB(@today, INTERVAL 12 MONTH),103,2013,3,1,'COPD exacerbation, acute visit',9,UNHEX(REPLACE(UUID(),'-',''))),
(DATE_SUB(@today, INTERVAL 8 MONTH), 103,2014,3,1,'Depression follow-up, medication adjustment',9,UNHEX(REPLACE(UUID(),'-',''))),
(DATE_SUB(@today, INTERVAL 4 MONTH), 103,2015,3,1,'Thyroid labs review',9,UNHEX(REPLACE(UUID(),'-',''))),
(DATE_SUB(@today, INTERVAL 1 MONTH), 103,2016,3,1,'COPD maintenance, pulmonary function',9,UNHEX(REPLACE(UUID(),'-',''))),

-- Dorothy Williams (104) — 5 encounters
(DATE_SUB(@today, INTERVAL 18 MONTH),104,2017,3,1,'Annual wellness exam',5,UNHEX(REPLACE(UUID(),'-',''))),
(DATE_SUB(@today, INTERVAL 13 MONTH),104,2018,3,1,'CHF exacerbation, weight gain',9,UNHEX(REPLACE(UUID(),'-',''))),
(DATE_SUB(@today, INTERVAL 9 MONTH), 104,2019,3,1,'A-fib follow-up, anticoagulation review',9,UNHEX(REPLACE(UUID(),'-',''))),
(DATE_SUB(@today, INTERVAL 4 MONTH), 104,2020,3,1,'Diabetes management, A1c review',9,UNHEX(REPLACE(UUID(),'-',''))),
(DATE_SUB(@today, INTERVAL 3 WEEK),  104,2021,3,1,'Follow-up: medication titration',9,UNHEX(REPLACE(UUID(),'-',''))),

-- Ahmed Hassan (105) — 3 encounters (sparse)
(DATE_SUB(@today, INTERVAL 12 MONTH),105,2022,3,1,'New patient intake',5,UNHEX(REPLACE(UUID(),'-',''))),
(DATE_SUB(@today, INTERVAL 6 MONTH), 105,2023,3,1,'Acute visit: back pain',9,UNHEX(REPLACE(UUID(),'-',''))),
(DATE_SUB(@today, INTERVAL 2 MONTH), 105,2024,3,1,'Follow-up',9,UNHEX(REPLACE(UUID(),'-',''))),

-- Linda Okafor (106) — 4 encounters
(DATE_SUB(@today, INTERVAL 15 MONTH),106,2025,3,1,'Annual wellness exam',5,UNHEX(REPLACE(UUID(),'-',''))),
(DATE_SUB(@today, INTERVAL 10 MONTH),106,2026,3,1,'Hypertension follow-up',9,UNHEX(REPLACE(UUID(),'-',''))),
(DATE_SUB(@today, INTERVAL 5 MONTH), 106,2027,3,1,'Osteoporosis management, DEXA discussion',9,UNHEX(REPLACE(UUID(),'-',''))),
(DATE_SUB(@today, INTERVAL 1 MONTH), 106,2028,3,1,'Thyroid labs review, BP check',9,UNHEX(REPLACE(UUID(),'-',''))),

-- Register encounters in forms table
-- (Required for encounters to appear in UI and service queries)
(DATE_SUB(@today, INTERVAL 14 MONTH),100,2000,3,1,'',5,UNHEX(REPLACE(UUID(),'-','')));
-- ^ dummy row to end VALUES; actual forms entries follow below.

-- Remove the dummy row
DELETE FROM form_encounter WHERE pid = 100 AND encounter = 2000
  AND date = DATE_SUB(@today, INTERVAL 14 MONTH)
  ORDER BY id DESC LIMIT 1;

-- Register all encounters in the forms table (formdir = 'newpatient')
INSERT INTO `forms` (`date`,`encounter`,`form_name`,`form_id`,`pid`,`user`,`formdir`,`authorized`)
SELECT fe.date, fe.encounter, 'New Patient Encounter', fe.id, fe.pid, 'admin', 'newpatient', 1
FROM form_encounter fe
WHERE fe.pid BETWEEN 100 AND 106 AND fe.encounter BETWEEN 2000 AND 2028;


-- =============================================================================
-- PROBLEM LIST  (lists, type = 'medical_problem')
-- =============================================================================

INSERT INTO `lists`
(`uuid`,`pid`,`type`,`title`,`diagnosis`,`begdate`,`activity`,`comments`)
VALUES
-- Margaret Chen (100) — complex chronic profile
(UNHEX(REPLACE(UUID(),'-','')),100,'medical_problem','Type 2 diabetes mellitus','ICD10:E11.65','2015-03-10',1,'With hyperglycemia. CKD stage 3 complication.'),
(UNHEX(REPLACE(UUID(),'-','')),100,'medical_problem','Chronic kidney disease, stage 3','ICD10:N18.3','2018-07-22',1,'eGFR 38 mL/min. Nephrology co-managing.'),
(UNHEX(REPLACE(UUID(),'-','')),100,'medical_problem','Essential hypertension','ICD10:I10','2010-01-15',1,'Well controlled on current regimen.'),
(UNHEX(REPLACE(UUID(),'-','')),100,'medical_problem','Hyperlipidemia','ICD10:E78.5','2012-06-01',1,'On statin therapy.'),
(UNHEX(REPLACE(UUID(),'-','')),100,'medical_problem','Atrial fibrillation','ICD10:I48.91','2020-11-03',1,'On warfarin for stroke prophylaxis.'),

-- James Washington (101) — moderate
(UNHEX(REPLACE(UUID(),'-','')),101,'medical_problem','Essential hypertension','ICD10:I10','2018-04-20',1,'Suboptimally controlled. BP goal < 130/80.'),
(UNHEX(REPLACE(UUID(),'-','')),101,'medical_problem','Mixed hyperlipidemia','ICD10:E78.2','2019-09-15',1,'LDL at goal on rosuvastatin.'),
(UNHEX(REPLACE(UUID(),'-','')),101,'medical_problem','Prediabetes','ICD10:R73.03','2024-06-10',1,'A1c 6.2%. Lifestyle counseling.'),

-- Sarah Martinez (102) — healthy
(UNHEX(REPLACE(UUID(),'-','')),102,'medical_problem','Seasonal allergic rhinitis','ICD10:J30.2','2020-03-01',1,'Mild, managed with OTC antihistamines.'),

-- Robert Kim (103) — COPD, hypothyroid, depression
(UNHEX(REPLACE(UUID(),'-','')),103,'medical_problem','COPD with acute exacerbation','ICD10:J44.1','2016-05-12',1,'Former smoker, 30 pack-year history. FEV1 55%.'),
(UNHEX(REPLACE(UUID(),'-','')),103,'medical_problem','Hypothyroidism','ICD10:E03.9','2019-02-28',1,'On levothyroxine, TSH at goal.'),
(UNHEX(REPLACE(UUID(),'-','')),103,'medical_problem','Major depressive disorder, recurrent','ICD10:F33.1','2021-08-15',1,'Moderate severity. On sertraline.'),
(UNHEX(REPLACE(UUID(),'-','')),103,'medical_problem','Hyperlipidemia','ICD10:E78.5','2017-11-01',1,'On atorvastatin.'),

-- Dorothy Williams (104) — CHF, A-fib, T2DM
(UNHEX(REPLACE(UUID(),'-','')),104,'medical_problem','Heart failure with reduced ejection fraction','ICD10:I50.22','2019-06-10',1,'EF 35%. NYHA class II. On guideline-directed therapy.'),
(UNHEX(REPLACE(UUID(),'-','')),104,'medical_problem','Atrial fibrillation, persistent','ICD10:I48.1','2019-06-10',1,'Rate controlled. On apixaban.'),
(UNHEX(REPLACE(UUID(),'-','')),104,'medical_problem','Type 2 diabetes mellitus','ICD10:E11.65','2008-04-01',1,'With hyperglycemia. A1c above goal.'),
(UNHEX(REPLACE(UUID(),'-','')),104,'medical_problem','Essential hypertension','ICD10:I10','2005-12-01',1,'On multiple agents.'),
(UNHEX(REPLACE(UUID(),'-','')),104,'medical_problem','Obesity','ICD10:E66.01','2010-01-01',1,'BMI 34.2. Nutrition counseling ongoing.'),

-- Ahmed Hassan (105) — sparse
(UNHEX(REPLACE(UUID(),'-','')),105,'medical_problem','Low back pain','ICD10:M54.5','2025-10-01',1,'Acute episode.'),

-- Linda Okafor (106) — moderate
(UNHEX(REPLACE(UUID(),'-','')),106,'medical_problem','Essential hypertension','ICD10:I10','2015-09-10',1,'Well controlled on amlodipine/lisinopril.'),
(UNHEX(REPLACE(UUID(),'-','')),106,'medical_problem','Hypothyroidism','ICD10:E03.9','2017-03-15',1,'Stable on levothyroxine.'),
(UNHEX(REPLACE(UUID(),'-','')),106,'medical_problem','Postmenopausal osteoporosis','ICD10:M81.0','2022-01-20',1,'T-score -2.8 lumbar spine. On alendronate.'),
(UNHEX(REPLACE(UUID(),'-','')),106,'medical_problem','Vitamin D deficiency','ICD10:E55.9','2022-01-20',1,'On supplementation.');


-- =============================================================================
-- ALLERGIES  (lists, type = 'allergy')
-- =============================================================================

INSERT INTO `lists`
(`uuid`,`pid`,`type`,`title`,`begdate`,`activity`,`severity_al`,`reaction`)
VALUES
-- Margaret Chen (100) — penicillin allergy
(UNHEX(REPLACE(UUID(),'-','')),100,'allergy','Penicillin','2010-01-01',1,'moderate','Rash, hives'),
(UNHEX(REPLACE(UUID(),'-','')),100,'allergy','Sulfonamides','2015-05-01',1,'mild','Nausea'),

-- James Washington (101) — NSAID sensitivity
(UNHEX(REPLACE(UUID(),'-','')),101,'allergy','Ibuprofen (NSAIDs)','2019-03-15',1,'moderate','GI upset, borderline renal'),
(UNHEX(REPLACE(UUID(),'-','')),101,'allergy','Latex','2020-01-01',1,'severe','Anaphylaxis'),

-- Sarah Martinez (102) — NKDA (no allergy rows = NKDA in the copilot)

-- Robert Kim (103) — sulfa allergy
(UNHEX(REPLACE(UUID(),'-','')),103,'allergy','Sulfamethoxazole','2016-08-01',1,'severe','Stevens-Johnson syndrome'),

-- Dorothy Williams (104) — ACE inhibitor cough
(UNHEX(REPLACE(UUID(),'-','')),104,'allergy','Lisinopril','2012-04-01',1,'moderate','Persistent dry cough'),
(UNHEX(REPLACE(UUID(),'-','')),104,'allergy','Codeine','2005-01-01',1,'mild','Nausea, constipation'),

-- Ahmed Hassan (105) — no allergy data entered (tests incomplete data)

-- Linda Okafor (106) — penicillin
(UNHEX(REPLACE(UUID(),'-','')),106,'allergy','Penicillin','2008-06-01',1,'severe','Angioedema');


-- =============================================================================
-- MEDICATIONS — prescriptions table (active Rx)
-- =============================================================================
-- At least one patient (Margaret Chen) is on warfarin + aspirin to exercise
-- the medication interaction detection path.
-- =============================================================================

INSERT INTO `prescriptions`
(`uuid`,`patient_id`,`provider_id`,`drug`,`rxnorm_drugcode`,`dosage`,`route`,
 `form`,`interval`,`quantity`,`refills`,`active`,`start_date`,`date_added`,
 `txDate`,`usage_category_title`,`request_intent_title`)
VALUES
-- Margaret Chen (100) — 6 medications including warfarin + aspirin interaction
(UNHEX(REPLACE(UUID(),'-','')),100,1,'Warfarin 5mg tablet','855332','5 mg','Oral',
 2,9,30,3,1,DATE_SUB(@today, INTERVAL 4 YEAR),DATE_SUB(@today, INTERVAL 4 YEAR),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),100,1,'Aspirin 81mg tablet','243670','81 mg','Oral',
 2,9,90,5,1,DATE_SUB(@today, INTERVAL 3 YEAR),DATE_SUB(@today, INTERVAL 3 YEAR),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),100,1,'Lisinopril 20mg tablet','314076','20 mg','Oral',
 2,9,30,5,1,DATE_SUB(@today, INTERVAL 10 YEAR),DATE_SUB(@today, INTERVAL 10 YEAR),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),100,1,'Metformin 1000mg tablet','861007','1000 mg','Oral',
 2,1,60,5,1,DATE_SUB(@today, INTERVAL 8 YEAR),DATE_SUB(@today, INTERVAL 8 YEAR),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),100,1,'Atorvastatin 40mg tablet','259255','40 mg','Oral',
 2,16,30,5,1,DATE_SUB(@today, INTERVAL 7 YEAR),DATE_SUB(@today, INTERVAL 7 YEAR),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),100,1,'Amlodipine 10mg tablet','329528','10 mg','Oral',
 2,9,30,5,1,DATE_SUB(@today, INTERVAL 5 YEAR),DATE_SUB(@today, INTERVAL 5 YEAR),'1970-01-01','',''),

-- James Washington (101) — 4 medications
(UNHEX(REPLACE(UUID(),'-','')),101,1,'Lisinopril 40mg tablet','314077','40 mg','Oral',
 2,9,30,5,1,DATE_SUB(@today, INTERVAL 5 YEAR),DATE_SUB(@today, INTERVAL 5 YEAR),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),101,1,'Hydrochlorothiazide 25mg tablet','310798','25 mg','Oral',
 2,9,30,5,1,DATE_SUB(@today, INTERVAL 5 YEAR),DATE_SUB(@today, INTERVAL 5 YEAR),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),101,1,'Rosuvastatin 20mg tablet','859751','20 mg','Oral',
 2,16,30,5,1,DATE_SUB(@today, INTERVAL 4 YEAR),DATE_SUB(@today, INTERVAL 4 YEAR),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),101,1,'Metformin 500mg tablet','861004','500 mg','Oral',
 2,1,60,5,1,DATE_SUB(@today, INTERVAL 1 YEAR),DATE_SUB(@today, INTERVAL 1 YEAR),'1970-01-01','',''),

-- Sarah Martinez (102) — 2 medications (healthy)
(UNHEX(REPLACE(UUID(),'-','')),102,1,'Loratadine 10mg tablet','324026','10 mg','Oral',
 2,9,30,5,1,DATE_SUB(@today, INTERVAL 2 YEAR),DATE_SUB(@today, INTERVAL 2 YEAR),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),102,1,'Norgestimate-ethinyl estradiol tablet','749785','1 tablet','Oral',
 2,9,28,5,1,DATE_SUB(@today, INTERVAL 1 YEAR),DATE_SUB(@today, INTERVAL 1 YEAR),'1970-01-01','',''),

-- Robert Kim (103) — 5 medications
(UNHEX(REPLACE(UUID(),'-','')),103,1,'Tiotropium 18mcg inhaler','575922','18 mcg','Inhalation',
 12,9,30,3,1,DATE_SUB(@today, INTERVAL 6 YEAR),DATE_SUB(@today, INTERVAL 6 YEAR),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),103,1,'Albuterol 90mcg inhaler','245314','90 mcg','Inhalation',
 12,17,1,5,1,DATE_SUB(@today, INTERVAL 6 YEAR),DATE_SUB(@today, INTERVAL 6 YEAR),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),103,1,'Levothyroxine 75mcg tablet','966247','75 mcg','Oral',
 2,9,30,5,1,DATE_SUB(@today, INTERVAL 5 YEAR),DATE_SUB(@today, INTERVAL 5 YEAR),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),103,1,'Sertraline 100mg tablet','312940','100 mg','Oral',
 2,9,30,5,1,DATE_SUB(@today, INTERVAL 3 YEAR),DATE_SUB(@today, INTERVAL 3 YEAR),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),103,1,'Atorvastatin 20mg tablet','259254','20 mg','Oral',
 2,16,30,5,1,DATE_SUB(@today, INTERVAL 5 YEAR),DATE_SUB(@today, INTERVAL 5 YEAR),'1970-01-01','',''),

-- Dorothy Williams (104) — 6 medications
(UNHEX(REPLACE(UUID(),'-','')),104,1,'Carvedilol 25mg tablet','200031','25 mg','Oral',
 2,1,60,5,1,DATE_SUB(@today, INTERVAL 5 YEAR),DATE_SUB(@today, INTERVAL 5 YEAR),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),104,1,'Sacubitril-valsartan 97/103mg tablet','1656354','97/103 mg','Oral',
 2,1,60,3,1,DATE_SUB(@today, INTERVAL 3 YEAR),DATE_SUB(@today, INTERVAL 3 YEAR),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),104,1,'Apixaban 5mg tablet','1364430','5 mg','Oral',
 2,1,60,5,1,DATE_SUB(@today, INTERVAL 5 YEAR),DATE_SUB(@today, INTERVAL 5 YEAR),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),104,1,'Furosemide 40mg tablet','200801','40 mg','Oral',
 2,9,30,5,1,DATE_SUB(@today, INTERVAL 5 YEAR),DATE_SUB(@today, INTERVAL 5 YEAR),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),104,1,'Metformin 1000mg tablet','861007','1000 mg','Oral',
 2,1,60,5,1,DATE_SUB(@today, INTERVAL 15 YEAR),DATE_SUB(@today, INTERVAL 15 YEAR),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),104,1,'Empagliflozin 25mg tablet','1545684','25 mg','Oral',
 2,9,30,3,1,DATE_SUB(@today, INTERVAL 1 YEAR),DATE_SUB(@today, INTERVAL 1 YEAR),'1970-01-01','',''),

-- Ahmed Hassan (105) — 2 medications (sparse)
(UNHEX(REPLACE(UUID(),'-','')),105,1,'Naproxen 500mg tablet','198013','500 mg','Oral',
 2,1,60,1,1,DATE_SUB(@today, INTERVAL 6 MONTH),DATE_SUB(@today, INTERVAL 6 MONTH),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),105,1,'Cyclobenzaprine 10mg tablet','197446','10 mg','Oral',
 2,2,90,0,1,DATE_SUB(@today, INTERVAL 6 MONTH),DATE_SUB(@today, INTERVAL 6 MONTH),'1970-01-01','',''),

-- Linda Okafor (106) — 5 medications
(UNHEX(REPLACE(UUID(),'-','')),106,1,'Amlodipine 5mg tablet','329526','5 mg','Oral',
 2,9,30,5,1,DATE_SUB(@today, INTERVAL 7 YEAR),DATE_SUB(@today, INTERVAL 7 YEAR),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),106,1,'Lisinopril 10mg tablet','314075','10 mg','Oral',
 2,9,30,5,1,DATE_SUB(@today, INTERVAL 7 YEAR),DATE_SUB(@today, INTERVAL 7 YEAR),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),106,1,'Levothyroxine 50mcg tablet','966245','50 mcg','Oral',
 2,9,30,5,1,DATE_SUB(@today, INTERVAL 6 YEAR),DATE_SUB(@today, INTERVAL 6 YEAR),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),106,1,'Alendronate 70mg tablet','198766','70 mg','Oral',
 2,19,4,5,1,DATE_SUB(@today, INTERVAL 3 YEAR),DATE_SUB(@today, INTERVAL 3 YEAR),'1970-01-01','',''),
(UNHEX(REPLACE(UUID(),'-','')),106,1,'Cholecalciferol 2000 IU tablet','259333','2000 IU','Oral',
 2,9,30,5,1,DATE_SUB(@today, INTERVAL 3 YEAR),DATE_SUB(@today, INTERVAL 3 YEAR),'1970-01-01','','');


-- =============================================================================
-- MEDICATIONS — lists table (type = 'medication')
-- =============================================================================
-- Duplicate a few meds in the lists table to exercise deduplication logic.
-- These overlap with prescriptions above by sharing the same RxNorm code.
-- =============================================================================

INSERT INTO `lists`
(`uuid`,`pid`,`type`,`title`,`diagnosis`,`begdate`,`activity`,`comments`)
VALUES
(UNHEX(REPLACE(UUID(),'-','')),100,'medication','Warfarin 5mg','RXNORM:855332',DATE_SUB(@today, INTERVAL 4 YEAR),1,'Anticoagulation for A-fib'),
(UNHEX(REPLACE(UUID(),'-','')),100,'medication','Metformin 1000mg','RXNORM:861007',DATE_SUB(@today, INTERVAL 8 YEAR),1,'T2DM management'),
(UNHEX(REPLACE(UUID(),'-','')),104,'medication','Apixaban 5mg','RXNORM:1364430',DATE_SUB(@today, INTERVAL 5 YEAR),1,'A-fib anticoagulation'),
(UNHEX(REPLACE(UUID(),'-','')),104,'medication','Metformin 1000mg','RXNORM:861007',DATE_SUB(@today, INTERVAL 15 YEAR),1,'T2DM management'),
(UNHEX(REPLACE(UUID(),'-','')),106,'medication','Amlodipine 5mg','RXNORM:329526',DATE_SUB(@today, INTERVAL 7 YEAR),1,'Hypertension');


-- =============================================================================
-- VITALS  (form_vitals)
-- =============================================================================
-- 2–3 sets per patient. James Washington (101) has elevated BP readings.
-- All values in Imperial (temp °F, weight lbs, height inches).
-- =============================================================================

INSERT INTO `form_vitals`
(`uuid`,`date`,`pid`,`bps`,`bpd`,`weight`,`height`,`temperature`,`pulse`,
 `respiration`,`BMI`,`oxygen_saturation`)
VALUES
-- Margaret Chen (100)
(UNHEX(REPLACE(UUID(),'-','')),DATE_SUB(@today, INTERVAL 6 MONTH), 100,'132','78','145','62','98.2','74','16','26.5','97'),
(UNHEX(REPLACE(UUID(),'-','')),DATE_SUB(@today, INTERVAL 3 MONTH), 100,'128','76','143','62','98.6','72','16','26.2','96'),
(UNHEX(REPLACE(UUID(),'-','')),DATE_SUB(@today, INTERVAL 2 WEEK),  100,'134','80','144','62','98.4','76','16','26.3','97'),

-- James Washington (101) — elevated BP
(UNHEX(REPLACE(UUID(),'-','')),DATE_SUB(@today, INTERVAL 5 MONTH), 101,'158','96','225','71','98.4','82','18','31.4','98'),
(UNHEX(REPLACE(UUID(),'-','')),DATE_SUB(@today, INTERVAL 1 MONTH), 101,'162','98','228','71','98.6','84','18','31.8','97'),
(UNHEX(REPLACE(UUID(),'-','')),DATE_SUB(@today, INTERVAL 1 WEEK),  101,'156','94','226','71','98.2','80','16','31.5','98'),

-- Sarah Martinez (102) — healthy
(UNHEX(REPLACE(UUID(),'-','')),DATE_SUB(@today, INTERVAL 8 MONTH), 102,'118','72','135','65','98.6','68','14','22.5','99'),
(UNHEX(REPLACE(UUID(),'-','')),DATE_SUB(@today, INTERVAL 2 MONTH), 102,'116','70','134','65','98.4','66','14','22.3','99'),

-- Robert Kim (103)
(UNHEX(REPLACE(UUID(),'-','')),DATE_SUB(@today, INTERVAL 4 MONTH), 103,'126','78','172','69','98.2','78','20','25.4','93'),
(UNHEX(REPLACE(UUID(),'-','')),DATE_SUB(@today, INTERVAL 1 MONTH), 103,'124','76','170','69','98.4','76','18','25.1','94'),

-- Dorothy Williams (104)
(UNHEX(REPLACE(UUID(),'-','')),DATE_SUB(@today, INTERVAL 4 MONTH), 104,'142','86','198','64','98.6','88','20','34.0','95'),
(UNHEX(REPLACE(UUID(),'-','')),DATE_SUB(@today, INTERVAL 3 WEEK),  104,'138','84','195','64','98.4','84','18','33.5','96'),

-- Ahmed Hassan (105) — only 1 set
(UNHEX(REPLACE(UUID(),'-','')),DATE_SUB(@today, INTERVAL 6 MONTH), 105,'122','76','185','70','98.4','72','16','26.5','98'),

-- Linda Okafor (106)
(UNHEX(REPLACE(UUID(),'-','')),DATE_SUB(@today, INTERVAL 5 MONTH), 106,'130','80','165','66','98.6','72','16','26.6','98'),
(UNHEX(REPLACE(UUID(),'-','')),DATE_SUB(@today, INTERVAL 1 MONTH), 106,'128','78','163','66','98.4','70','16','26.3','98');


-- Register vitals in forms table so they appear in service queries
INSERT INTO `forms` (`date`,`encounter`,`form_name`,`form_id`,`pid`,`user`,`formdir`,`authorized`)
SELECT fv.date, fe.encounter, 'Vitals', fv.id, fv.pid, 'admin', 'vitals', 1
FROM form_vitals fv
JOIN form_encounter fe ON fe.pid = fv.pid
  AND fe.date = (
    SELECT MAX(fe2.date) FROM form_encounter fe2
    WHERE fe2.pid = fv.pid AND fe2.date <= fv.date AND fe2.encounter BETWEEN 2000 AND 2028
  )
WHERE fv.pid BETWEEN 100 AND 106;


-- =============================================================================
-- LAB RESULTS  (procedure_order → procedure_report → procedure_result)
-- =============================================================================
-- Margaret Chen (100): Critical K+ 6.7, elevated creatinine 2.1, A1c 7.8
-- James Washington (101): Borderline A1c 6.2, normal lipids
-- Dorothy Williams (104): High A1c 9.8, BNP elevated
-- Others: routine normals
-- =============================================================================

-- Procedure orders
INSERT INTO `procedure_order`
(`procedure_order_id`,`uuid`,`patient_id`,`provider_id`,`encounter_id`,`date_ordered`,
 `date_collected`,`order_status`)
VALUES
-- Margaret Chen (100) — 3 lab orders
(5000,UNHEX(REPLACE(UUID(),'-','')),100,1,2002,DATE_SUB(@today, INTERVAL 6 MONTH),DATE_SUB(@today, INTERVAL 6 MONTH),'complete'),
(5001,UNHEX(REPLACE(UUID(),'-','')),100,1,2003,DATE_SUB(@today, INTERVAL 3 MONTH),DATE_SUB(@today, INTERVAL 3 MONTH),'complete'),
(5002,UNHEX(REPLACE(UUID(),'-','')),100,1,2004,DATE_SUB(@today, INTERVAL 2 WEEK),DATE_SUB(@today, INTERVAL 2 WEEK),'complete'),

-- James Washington (101) — 2 lab orders
(5003,UNHEX(REPLACE(UUID(),'-','')),101,1,2007,DATE_SUB(@today, INTERVAL 5 MONTH),DATE_SUB(@today, INTERVAL 5 MONTH),'complete'),
(5004,UNHEX(REPLACE(UUID(),'-','')),101,1,2008,DATE_SUB(@today, INTERVAL 1 MONTH),DATE_SUB(@today, INTERVAL 1 MONTH),'complete'),

-- Sarah Martinez (102) — 1 lab order (healthy baseline)
(5005,UNHEX(REPLACE(UUID(),'-','')),102,1,2009,DATE_SUB(@today, INTERVAL 14 MONTH),DATE_SUB(@today, INTERVAL 14 MONTH),'complete'),

-- Robert Kim (103) — 2 lab orders
(5006,UNHEX(REPLACE(UUID(),'-','')),103,1,2015,DATE_SUB(@today, INTERVAL 4 MONTH),DATE_SUB(@today, INTERVAL 4 MONTH),'complete'),
(5007,UNHEX(REPLACE(UUID(),'-','')),103,1,2016,DATE_SUB(@today, INTERVAL 1 MONTH),DATE_SUB(@today, INTERVAL 1 MONTH),'complete'),

-- Dorothy Williams (104) — 2 lab orders
(5008,UNHEX(REPLACE(UUID(),'-','')),104,1,2020,DATE_SUB(@today, INTERVAL 4 MONTH),DATE_SUB(@today, INTERVAL 4 MONTH),'complete'),
(5009,UNHEX(REPLACE(UUID(),'-','')),104,1,2021,DATE_SUB(@today, INTERVAL 3 WEEK),DATE_SUB(@today, INTERVAL 3 WEEK),'complete'),

-- Ahmed Hassan (105) — 1 lab order (sparse)
(5010,UNHEX(REPLACE(UUID(),'-','')),105,1,2022,DATE_SUB(@today, INTERVAL 12 MONTH),DATE_SUB(@today, INTERVAL 12 MONTH),'complete'),

-- Linda Okafor (106) — 2 lab orders
(5011,UNHEX(REPLACE(UUID(),'-','')),106,1,2027,DATE_SUB(@today, INTERVAL 5 MONTH),DATE_SUB(@today, INTERVAL 5 MONTH),'complete'),
(5012,UNHEX(REPLACE(UUID(),'-','')),106,1,2028,DATE_SUB(@today, INTERVAL 1 MONTH),DATE_SUB(@today, INTERVAL 1 MONTH),'complete');


-- Procedure reports (one report per order for simplicity)
INSERT INTO `procedure_report`
(`procedure_report_id`,`uuid`,`procedure_order_id`,`date_report`,`report_status`,`review_status`)
VALUES
(6000,UNHEX(REPLACE(UUID(),'-','')),5000,DATE_SUB(@today, INTERVAL 6 MONTH),'final','reviewed'),
(6001,UNHEX(REPLACE(UUID(),'-','')),5001,DATE_SUB(@today, INTERVAL 3 MONTH),'final','reviewed'),
(6002,UNHEX(REPLACE(UUID(),'-','')),5002,DATE_SUB(@today, INTERVAL 2 WEEK),'final','reviewed'),
(6003,UNHEX(REPLACE(UUID(),'-','')),5003,DATE_SUB(@today, INTERVAL 5 MONTH),'final','reviewed'),
(6004,UNHEX(REPLACE(UUID(),'-','')),5004,DATE_SUB(@today, INTERVAL 1 MONTH),'final','reviewed'),
(6005,UNHEX(REPLACE(UUID(),'-','')),5005,DATE_SUB(@today, INTERVAL 14 MONTH),'final','reviewed'),
(6006,UNHEX(REPLACE(UUID(),'-','')),5006,DATE_SUB(@today, INTERVAL 4 MONTH),'final','reviewed'),
(6007,UNHEX(REPLACE(UUID(),'-','')),5007,DATE_SUB(@today, INTERVAL 1 MONTH),'final','reviewed'),
(6008,UNHEX(REPLACE(UUID(),'-','')),5008,DATE_SUB(@today, INTERVAL 4 MONTH),'final','reviewed'),
(6009,UNHEX(REPLACE(UUID(),'-','')),5009,DATE_SUB(@today, INTERVAL 3 WEEK),'final','reviewed'),
(6010,UNHEX(REPLACE(UUID(),'-','')),5010,DATE_SUB(@today, INTERVAL 12 MONTH),'final','reviewed'),
(6011,UNHEX(REPLACE(UUID(),'-','')),5011,DATE_SUB(@today, INTERVAL 5 MONTH),'final','reviewed'),
(6012,UNHEX(REPLACE(UUID(),'-','')),5012,DATE_SUB(@today, INTERVAL 1 MONTH),'final','reviewed');


-- Procedure results (individual lab values)
INSERT INTO `procedure_result`
(`uuid`,`procedure_report_id`,`result_code`,`result_text`,`date`,`units`,`result`,
 `range`,`abnormal`,`result_status`)
VALUES
-- =========================================================================
-- Margaret Chen (100) — Report 6000 (6 months ago): CMP + A1c
-- =========================================================================
(UNHEX(REPLACE(UUID(),'-','')),6000,'2345-7','Glucose',DATE_SUB(@today, INTERVAL 6 MONTH),'mg/dL','142','70-100','high','final'),
(UNHEX(REPLACE(UUID(),'-','')),6000,'2160-0','Creatinine',DATE_SUB(@today, INTERVAL 6 MONTH),'mg/dL','1.9','0.6-1.2','high','final'),
(UNHEX(REPLACE(UUID(),'-','')),6000,'6298-4','Potassium',DATE_SUB(@today, INTERVAL 6 MONTH),'mEq/L','5.2','3.5-5.0','high','final'),
(UNHEX(REPLACE(UUID(),'-','')),6000,'2951-2','Sodium',DATE_SUB(@today, INTERVAL 6 MONTH),'mEq/L','139','136-145','no','final'),
(UNHEX(REPLACE(UUID(),'-','')),6000,'4548-4','Hemoglobin A1c',DATE_SUB(@today, INTERVAL 6 MONTH),'%','7.8','4.0-5.6','high','final'),
(UNHEX(REPLACE(UUID(),'-','')),6000,'33914-3','eGFR',DATE_SUB(@today, INTERVAL 6 MONTH),'mL/min/1.73m2','42','>=60','low','final'),

-- Report 6001 (3 months ago): CMP recheck
(UNHEX(REPLACE(UUID(),'-','')),6001,'2345-7','Glucose',DATE_SUB(@today, INTERVAL 3 MONTH),'mg/dL','156','70-100','high','final'),
(UNHEX(REPLACE(UUID(),'-','')),6001,'2160-0','Creatinine',DATE_SUB(@today, INTERVAL 3 MONTH),'mg/dL','2.1','0.6-1.2','high','final'),
(UNHEX(REPLACE(UUID(),'-','')),6001,'6298-4','Potassium',DATE_SUB(@today, INTERVAL 3 MONTH),'mEq/L','5.8','3.5-5.0','high','final'),
(UNHEX(REPLACE(UUID(),'-','')),6001,'5902-2','INR',DATE_SUB(@today, INTERVAL 3 MONTH),'','2.8','2.0-3.0','no','final'),

-- Report 6002 (2 weeks ago): CRITICAL K+ 6.7, creatinine worsening
(UNHEX(REPLACE(UUID(),'-','')),6002,'6298-4','Potassium',DATE_SUB(@today, INTERVAL 2 WEEK),'mEq/L','6.7','3.5-5.0','high','final'),
(UNHEX(REPLACE(UUID(),'-','')),6002,'2160-0','Creatinine',DATE_SUB(@today, INTERVAL 2 WEEK),'mg/dL','2.3','0.6-1.2','high','final'),
(UNHEX(REPLACE(UUID(),'-','')),6002,'33914-3','eGFR',DATE_SUB(@today, INTERVAL 2 WEEK),'mL/min/1.73m2','38','>=60','low','final'),
(UNHEX(REPLACE(UUID(),'-','')),6002,'2951-2','Sodium',DATE_SUB(@today, INTERVAL 2 WEEK),'mEq/L','137','136-145','no','final'),

-- =========================================================================
-- James Washington (101) — Report 6003 (5 months ago): lipids + A1c
-- =========================================================================
(UNHEX(REPLACE(UUID(),'-','')),6003,'2093-3','Total Cholesterol',DATE_SUB(@today, INTERVAL 5 MONTH),'mg/dL','198','<200','no','final'),
(UNHEX(REPLACE(UUID(),'-','')),6003,'2571-8','Triglycerides',DATE_SUB(@today, INTERVAL 5 MONTH),'mg/dL','165','<150','high','final'),
(UNHEX(REPLACE(UUID(),'-','')),6003,'2085-9','HDL Cholesterol',DATE_SUB(@today, INTERVAL 5 MONTH),'mg/dL','42','>40','no','final'),
(UNHEX(REPLACE(UUID(),'-','')),6003,'13457-7','LDL Cholesterol',DATE_SUB(@today, INTERVAL 5 MONTH),'mg/dL','118','<100','high','final'),
(UNHEX(REPLACE(UUID(),'-','')),6003,'4548-4','Hemoglobin A1c',DATE_SUB(@today, INTERVAL 5 MONTH),'%','6.2','4.0-5.6','high','final'),
(UNHEX(REPLACE(UUID(),'-','')),6003,'2345-7','Glucose',DATE_SUB(@today, INTERVAL 5 MONTH),'mg/dL','112','70-100','high','final'),

-- Report 6004 (1 month ago): BMP
(UNHEX(REPLACE(UUID(),'-','')),6004,'2160-0','Creatinine',DATE_SUB(@today, INTERVAL 1 MONTH),'mg/dL','1.0','0.6-1.2','no','final'),
(UNHEX(REPLACE(UUID(),'-','')),6004,'6298-4','Potassium',DATE_SUB(@today, INTERVAL 1 MONTH),'mEq/L','4.2','3.5-5.0','no','final'),
(UNHEX(REPLACE(UUID(),'-','')),6004,'2345-7','Glucose',DATE_SUB(@today, INTERVAL 1 MONTH),'mg/dL','108','70-100','high','final'),

-- =========================================================================
-- Sarah Martinez (102) — Report 6005: healthy baseline
-- =========================================================================
(UNHEX(REPLACE(UUID(),'-','')),6005,'2345-7','Glucose',DATE_SUB(@today, INTERVAL 14 MONTH),'mg/dL','88','70-100','no','final'),
(UNHEX(REPLACE(UUID(),'-','')),6005,'2160-0','Creatinine',DATE_SUB(@today, INTERVAL 14 MONTH),'mg/dL','0.8','0.6-1.2','no','final'),
(UNHEX(REPLACE(UUID(),'-','')),6005,'718-7','Hemoglobin',DATE_SUB(@today, INTERVAL 14 MONTH),'g/dL','13.5','12.0-16.0','no','final'),
(UNHEX(REPLACE(UUID(),'-','')),6005,'2093-3','Total Cholesterol',DATE_SUB(@today, INTERVAL 14 MONTH),'mg/dL','175','<200','no','final'),

-- =========================================================================
-- Robert Kim (103) — Report 6006 (4 months ago): TSH + lipids
-- =========================================================================
(UNHEX(REPLACE(UUID(),'-','')),6006,'3016-3','TSH',DATE_SUB(@today, INTERVAL 4 MONTH),'mIU/L','2.4','0.4-4.0','no','final'),
(UNHEX(REPLACE(UUID(),'-','')),6006,'2093-3','Total Cholesterol',DATE_SUB(@today, INTERVAL 4 MONTH),'mg/dL','188','<200','no','final'),
(UNHEX(REPLACE(UUID(),'-','')),6006,'13457-7','LDL Cholesterol',DATE_SUB(@today, INTERVAL 4 MONTH),'mg/dL','95','<100','no','final'),

-- Report 6007 (1 month ago): CBC
(UNHEX(REPLACE(UUID(),'-','')),6007,'6690-2','WBC',DATE_SUB(@today, INTERVAL 1 MONTH),'K/uL','7.2','4.5-11.0','no','final'),
(UNHEX(REPLACE(UUID(),'-','')),6007,'718-7','Hemoglobin',DATE_SUB(@today, INTERVAL 1 MONTH),'g/dL','14.1','13.5-17.5','no','final'),
(UNHEX(REPLACE(UUID(),'-','')),6007,'777-3','Platelets',DATE_SUB(@today, INTERVAL 1 MONTH),'K/uL','210','150-400','no','final'),

-- =========================================================================
-- Dorothy Williams (104) — Report 6008 (4 months ago): A1c 9.8, BNP
-- =========================================================================
(UNHEX(REPLACE(UUID(),'-','')),6008,'4548-4','Hemoglobin A1c',DATE_SUB(@today, INTERVAL 4 MONTH),'%','9.8','4.0-5.6','high','final'),
(UNHEX(REPLACE(UUID(),'-','')),6008,'2345-7','Glucose',DATE_SUB(@today, INTERVAL 4 MONTH),'mg/dL','245','70-100','high','final'),
(UNHEX(REPLACE(UUID(),'-','')),6008,'42637-9','BNP',DATE_SUB(@today, INTERVAL 4 MONTH),'pg/mL','480','<100','high','final'),
(UNHEX(REPLACE(UUID(),'-','')),6008,'2160-0','Creatinine',DATE_SUB(@today, INTERVAL 4 MONTH),'mg/dL','1.3','0.6-1.2','high','final'),
(UNHEX(REPLACE(UUID(),'-','')),6008,'6298-4','Potassium',DATE_SUB(@today, INTERVAL 4 MONTH),'mEq/L','4.8','3.5-5.0','no','final'),

-- Report 6009 (3 weeks ago): follow-up A1c + BMP
(UNHEX(REPLACE(UUID(),'-','')),6009,'4548-4','Hemoglobin A1c',DATE_SUB(@today, INTERVAL 3 WEEK),'%','9.2','4.0-5.6','high','final'),
(UNHEX(REPLACE(UUID(),'-','')),6009,'2345-7','Glucose',DATE_SUB(@today, INTERVAL 3 WEEK),'mg/dL','210','70-100','high','final'),
(UNHEX(REPLACE(UUID(),'-','')),6009,'2160-0','Creatinine',DATE_SUB(@today, INTERVAL 3 WEEK),'mg/dL','1.2','0.6-1.2','no','final'),
(UNHEX(REPLACE(UUID(),'-','')),6009,'6298-4','Potassium',DATE_SUB(@today, INTERVAL 3 WEEK),'mEq/L','3.4','3.5-5.0','low','final'),

-- =========================================================================
-- Ahmed Hassan (105) — Report 6010: sparse, only basic CBC
-- =========================================================================
(UNHEX(REPLACE(UUID(),'-','')),6010,'718-7','Hemoglobin',DATE_SUB(@today, INTERVAL 12 MONTH),'g/dL','15.0','13.5-17.5','no','final'),
(UNHEX(REPLACE(UUID(),'-','')),6010,'2345-7','Glucose',DATE_SUB(@today, INTERVAL 12 MONTH),'mg/dL','94','70-100','no','final'),

-- =========================================================================
-- Linda Okafor (106) — Report 6011 (5 months ago): TSH + CMP
-- =========================================================================
(UNHEX(REPLACE(UUID(),'-','')),6011,'3016-3','TSH',DATE_SUB(@today, INTERVAL 5 MONTH),'mIU/L','3.8','0.4-4.0','no','final'),
(UNHEX(REPLACE(UUID(),'-','')),6011,'2160-0','Creatinine',DATE_SUB(@today, INTERVAL 5 MONTH),'mg/dL','0.9','0.6-1.2','no','final'),
(UNHEX(REPLACE(UUID(),'-','')),6011,'17861-6','Calcium',DATE_SUB(@today, INTERVAL 5 MONTH),'mg/dL','9.2','8.5-10.5','no','final'),
(UNHEX(REPLACE(UUID(),'-','')),6011,'1742-6','ALT',DATE_SUB(@today, INTERVAL 5 MONTH),'U/L','22','7-56','no','final'),

-- Report 6012 (1 month ago): TSH recheck + Vitamin D
(UNHEX(REPLACE(UUID(),'-','')),6012,'3016-3','TSH',DATE_SUB(@today, INTERVAL 1 MONTH),'mIU/L','4.2','0.4-4.0','high','final'),
(UNHEX(REPLACE(UUID(),'-','')),6012,'1989-3','Vitamin D, 25-OH',DATE_SUB(@today, INTERVAL 1 MONTH),'ng/mL','28','30-100','low','final');


-- =============================================================================
-- IMMUNIZATIONS
-- =============================================================================
-- CVX codes: 141=Influenza, 33=Pneumococcal (PCV13), 109=Pneumococcal (PPSV23),
--            188=Zoster (Shingrix), 213=COVID-19, 08=Hep B, 03=MMR, 21=Varicella,
--            115=Tdap, 140=Influenza (high-dose)
--
-- Robert Kim (103): overdue for pneumococcal and shingles
-- Sarah Martinez (102): overdue for flu (last > 12 months ago)
-- =============================================================================

INSERT INTO `immunizations`
(`uuid`,`patient_id`,`administered_date`,`cvx_code`,`manufacturer`,`lot_number`,
 `route`,`administration_site`,`completion_status`,`added_erroneously`,`update_date`)
VALUES
-- Margaret Chen (100) — up to date
(UNHEX(REPLACE(UUID(),'-','')),100,DATE_SUB(@today, INTERVAL 5 MONTH),'140','Sanofi','FL2025A','intramuscular','left_deltoid','completed',0,NOW()),
(UNHEX(REPLACE(UUID(),'-','')),100,DATE_SUB(@today, INTERVAL 2 YEAR), '213','Pfizer','CV2024B','intramuscular','left_deltoid','completed',0,NOW()),
(UNHEX(REPLACE(UUID(),'-','')),100,DATE_SUB(@today, INTERVAL 3 YEAR), '188','GSK','SH2023A','intramuscular','left_deltoid','completed',0,NOW()),
(UNHEX(REPLACE(UUID(),'-','')),100,DATE_SUB(@today, INTERVAL 3 YEAR), '188','GSK','SH2023B','intramuscular','left_deltoid','completed',0,NOW()),
(UNHEX(REPLACE(UUID(),'-','')),100,DATE_SUB(@today, INTERVAL 5 YEAR), '33','Pfizer','PC2021A','intramuscular','left_deltoid','completed',0,NOW()),
(UNHEX(REPLACE(UUID(),'-','')),100,DATE_SUB(@today, INTERVAL 4 YEAR), '109','Merck','PP2022A','intramuscular','left_deltoid','completed',0,NOW()),

-- James Washington (101) — flu current, no shingles yet (age 55, not due until 50+)
(UNHEX(REPLACE(UUID(),'-','')),101,DATE_SUB(@today, INTERVAL 4 MONTH),'141','Sanofi','FL2025B','intramuscular','right_deltoid','completed',0,NOW()),
(UNHEX(REPLACE(UUID(),'-','')),101,DATE_SUB(@today, INTERVAL 2 YEAR), '213','Moderna','CV2024C','intramuscular','left_deltoid','completed',0,NOW()),
(UNHEX(REPLACE(UUID(),'-','')),101,DATE_SUB(@today, INTERVAL 8 YEAR), '115','Sanofi','TD2018A','intramuscular','left_deltoid','completed',0,NOW()),

-- Sarah Martinez (102) — flu overdue (last 14 months ago)
(UNHEX(REPLACE(UUID(),'-','')),102,DATE_SUB(@today, INTERVAL 14 MONTH),'141','Sanofi','FL2024A','intramuscular','left_deltoid','completed',0,NOW()),
(UNHEX(REPLACE(UUID(),'-','')),102,DATE_SUB(@today, INTERVAL 2 YEAR),  '213','Pfizer','CV2024A','intramuscular','left_deltoid','completed',0,NOW()),
(UNHEX(REPLACE(UUID(),'-','')),102,DATE_SUB(@today, INTERVAL 10 YEAR), '115','Sanofi','TD2016A','intramuscular','left_deltoid','completed',0,NOW()),

-- Robert Kim (103) — overdue: no pneumococcal, no shingles, flu overdue
(UNHEX(REPLACE(UUID(),'-','')),103,DATE_SUB(@today, INTERVAL 15 MONTH),'141','Sanofi','FL2024B','intramuscular','left_deltoid','completed',0,NOW()),
(UNHEX(REPLACE(UUID(),'-','')),103,DATE_SUB(@today, INTERVAL 6 YEAR),  '115','Sanofi','TD2020A','intramuscular','left_deltoid','completed',0,NOW()),
-- Note: NO pneumococcal or shingles vaccines — gap for a 67-year-old with COPD

-- Dorothy Williams (104) — mostly up to date
(UNHEX(REPLACE(UUID(),'-','')),104,DATE_SUB(@today, INTERVAL 3 MONTH),'140','Sanofi','FL2026A','intramuscular','left_deltoid','completed',0,NOW()),
(UNHEX(REPLACE(UUID(),'-','')),104,DATE_SUB(@today, INTERVAL 1 YEAR), '213','Pfizer','CV2025A','intramuscular','left_deltoid','completed',0,NOW()),
(UNHEX(REPLACE(UUID(),'-','')),104,DATE_SUB(@today, INTERVAL 2 YEAR), '188','GSK','SH2024A','intramuscular','left_deltoid','completed',0,NOW()),
(UNHEX(REPLACE(UUID(),'-','')),104,DATE_SUB(@today, INTERVAL 2 YEAR), '188','GSK','SH2024B','intramuscular','left_deltoid','completed',0,NOW()),
(UNHEX(REPLACE(UUID(),'-','')),104,DATE_SUB(@today, INTERVAL 6 YEAR), '33','Pfizer','PC2020A','intramuscular','left_deltoid','completed',0,NOW()),
(UNHEX(REPLACE(UUID(),'-','')),104,DATE_SUB(@today, INTERVAL 5 YEAR), '109','Merck','PP2021A','intramuscular','left_deltoid','completed',0,NOW()),

-- Ahmed Hassan (105) — no immunization records at all (incomplete data)

-- Linda Okafor (106) — flu current, shingles incomplete (1 dose only)
(UNHEX(REPLACE(UUID(),'-','')),106,DATE_SUB(@today, INTERVAL 5 MONTH),'141','Sanofi','FL2025C','intramuscular','left_deltoid','completed',0,NOW()),
(UNHEX(REPLACE(UUID(),'-','')),106,DATE_SUB(@today, INTERVAL 2 YEAR), '213','Moderna','CV2024D','intramuscular','left_deltoid','completed',0,NOW()),
(UNHEX(REPLACE(UUID(),'-','')),106,DATE_SUB(@today, INTERVAL 1 YEAR), '188','GSK','SH2025A','intramuscular','left_deltoid','completed',0,NOW()),
-- Note: Only 1 Shingrix dose — needs dose 2
(UNHEX(REPLACE(UUID(),'-','')),106,DATE_SUB(@today, INTERVAL 7 YEAR), '115','Sanofi','TD2019A','intramuscular','left_deltoid','completed',0,NOW());


-- =============================================================================
-- UUID GENERATION
-- =============================================================================
-- OpenEMR uses Ramsey UUID v4 (TimestampFirstComb codec), NOT MySQL UUID().
-- SQL-generated UNHEX(UUID()) values are incompatible with Uuid::fromBytes().
--
-- After running this SQL seed, run the companion PHP script to generate
-- proper UUIDs and register them:
--
--   docker compose exec openemr php \
--     /var/www/localhost/htdocs/openemr/interface/modules/custom_modules/\
--     oe-module-clinical-copilot/sql/seed-uuids.php
-- =============================================================================


-- =============================================================================
-- NOTES
-- =============================================================================
-- PREVENTIVE CARE GAPS (inferred from the data, not a separate table):
--
-- James Washington (101), age 55:
--   - No colonoscopy on record (due at 45+)
--   - A1c borderline — should recheck in 3-6 months
--
-- Robert Kim (103), age 67 with COPD:
--   - Missing PCV13 and PPSV23 (pneumococcal)
--   - Missing Shingrix series (recommended at 50+)
--   - Flu vaccine overdue (last 15 months ago)
--
-- Sarah Martinez (102), age 38:
--   - Flu vaccine overdue (last 14 months ago)
--
-- Linda Okafor (106), age 63:
--   - Last mammogram not on record (overdue if >2 years)
--   - Last DEXA not on record (has osteoporosis diagnosis)
--   - Only 1 of 2 Shingrix doses completed
--
-- Dorothy Williams (104), age 78:
--   - A1c 9.2% — well above goal, needs intensification
--
-- Margaret Chen (100), age 72:
--   - CRITICAL: K+ 6.7 — triggers DomainRulesEngine flag
--   - Warfarin + aspirin co-prescription — interaction signal
--   - Declining eGFR (42 → 38) — CKD progression
-- =============================================================================
