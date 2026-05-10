import { useEffect, useRef } from 'react';

/** Ported from OpenEMR `Documentation/help_files/medical_dashboard_help.php` (condensed for modal scroll). */
export function MedicalDashboardHelpModal({ onClose }: { onClose: () => void }) {
  const dialogRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    function onKey(e: KeyboardEvent) {
      if (e.key === 'Escape') onClose();
    }
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [onClose]);

  useEffect(() => {
    dialogRef.current?.focus();
  }, []);

  return (
    <>
      <div
        onClick={onClose}
        style={{
          position: 'fixed',
          inset: 0,
          backgroundColor: 'rgba(0,0,0,0.45)',
          zIndex: 1040,
        }}
        aria-hidden
      />
      <div
        ref={dialogRef}
        role="dialog"
        aria-modal="true"
        aria-labelledby="medical-dashboard-help-title"
        tabIndex={-1}
        style={{
          position: 'fixed',
          top: '50%',
          left: '50%',
          transform: 'translate(-50%, -50%)',
          zIndex: 1050,
          backgroundColor: '#fff',
          borderRadius: '6px',
          boxShadow: '0 8px 32px rgba(0,0,0,0.2)',
          width: 'min(720px, 94vw)',
          maxHeight: '88vh',
          display: 'flex',
          flexDirection: 'column',
          overflow: 'hidden',
        }}
      >
        <div
          className="d-flex align-items-center justify-content-between px-3 py-2 border-bottom"
          style={{ backgroundColor: '#e9ecef', flexShrink: 0 }}
        >
          <h2 id="medical-dashboard-help-title" className="h5 mb-0 fw-semibold">
            Medical Dashboard Help
          </h2>
          <button
            type="button"
            className="btn-close"
            aria-label="Close"
            onClick={onClose}
          />
        </div>

        <div
          className="px-3 py-3 small"
          style={{
            overflowY: 'auto',
            color: '#333',
            lineHeight: 1.5,
          }}
        >
          <p>
            The dashboard is the central location for convenient access to the patient&apos;s medical record.
          </p>
          <p>
            <i className="fas fa-lightbulb text-success me-1" aria-hidden />
            To familiarize yourself with the dashboard, try resizing the browser and this panel side-by-side with
            OpenEMR.
          </p>
          <p>The Dashboard page is divided into three sections:</p>
          <ul>
            <li>
              <a href="#mdh-header">Header</a>
            </li>
            <li>
              <a href="#mdh-navbar">Nav Bar</a>
            </li>
            <li>
              <a href="#mdh-data">Data Section</a>
            </li>
          </ul>

          <hr />

          <h3 className="h5 mt-3" id="mdh-header">
            Header
          </h3>
          <p>
            The header section shows patient-specific information across most pages related to the patient&apos;s
            medical record.
          </p>

          <p className="fw-bold mb-1">E-PRESCRIBING</p>
          <p>
            If Ensora eRx is enabled, Ensora MedEntry and Ensora Account Status buttons appear here.
            <span className="d-inline-flex gap-1 ms-1 align-middle">
              <span className="badge bg-secondary fw-normal">Ensora MedEntry</span>
              <span className="badge bg-secondary fw-normal">Ensora Account Status</span>
            </span>
          </p>
          <p>
            <i className="fas fa-exclamation-triangle text-danger me-1" aria-hidden />
            <strong>
              Administrator privileges are required to set up Ensora, with vendor technical support.
            </strong>
          </p>
          <p>
            Enable under Administration → Globals → Connectors → Enable Ensora eRx Service. Partner name, Ensora name,
            and password are provided by the vendor. Non-subscription alternatives include Weno and Allscripts.
          </p>
          <p>
            More on e-prescribing:{' '}
            <a href="https://www.open-emr.org/wiki/index.php/OpenEMR_ePrescribe" target="_blank" rel="noopener noreferrer">
              OpenEMR ePrescribe (wiki)
            </a>
            . e-Prescribing from OpenEMR is currently limited to the United States.
          </p>

          <p className="fw-bold mb-1">PATIENT PORTAL</p>
          <p>
            Portal information may appear in the header. Setup:{' '}
            <a href="https://www.open-emr.org/wiki/index.php/Patient_Portal" target="_blank" rel="noopener noreferrer">
              Patient Portal (wiki)
            </a>
            . Enable one portal type under Administration → Portal. Administrator privileges are required.
          </p>
          <p>
            If the patient has not authorized the portal, a message is shown. Authorization: Dashboard → Demographics →
            Edit → Choices → Allow Patient Portal.
          </p>

          <p className="fw-bold mb-1">DECEASED NOTIFICATION</p>
          <p>
            If the patient is deceased, a notification may appear in red when date of death is recorded under
            Demographics → Misc. The help icon opens context-sensitive help for each page.
          </p>

          <hr />

          <h3 className="h5 mt-3" id="mdh-navbar">
            Nav Bar
          </h3>
          <p>The Nav Bar navigates areas of the patient&apos;s medical record.</p>
          <p>Default items often include:</p>
          <ul>
            <li>Dashboard — summary of patient information</li>
            <li>History — medical, family, and social history</li>
            <li>Report — CCR, CCD, patient report</li>
            <li>Documents — scanned/faxed documents and templates</li>
            <li>Transactions — chart notes, referrals, billing/legal flags</li>
            <li>Issues — problems, allergies, medications, surgeries, dental</li>
            <li>Ledger — charges, payments, adjustments, balances</li>
            <li>External Data — data linked to encounters or procedures</li>
          </ul>
          <p>Each area may have its own help file in legacy OpenEMR.</p>

          <hr />

          <h3 className="h5 mt-3" id="mdh-data">
            Data Section
          </h3>
          <p>
            The data section lists patient-related widgets (cards). Editable when privileges allow. Unused cards can be
            hidden under Admin → Config → Appearance.
          </p>
          <ul>
            <li>Billing — balances and primary insurance summary</li>
            <li>Demographics — demographics and insurance</li>
            <li>
              Patient Reminders — preventive/follow-up reminders (
              <a href="https://www.open-emr.org/wiki/index.php/Patient_Reminders" target="_blank" rel="noopener noreferrer">
                wiki
              </a>
              )
            </li>
            <li>
              Disclosures — treatment/payment/operations disclosures (
              <a href="https://www.open-emr.org/wiki/index.php/7._Recording_Disclosure" target="_blank" rel="noopener noreferrer">
                wiki
              </a>
              )
            </li>
            <li>
              Amendments — patient amendment requests (
              <a href="https://www.open-emr.org/wiki/index.php/Amendments_(MU2)" target="_blank" rel="noopener noreferrer">
                wiki
              </a>
              )
            </li>
            <li>ID Card/Photos — from Documents → Patient Information</li>
            <li>Clinical Reminders — passive alerts from clinical decision rules</li>
            <li>Appointments / Recalls / Past appointments</li>
            <li>Medical Problems, Allergies, Medications, Immunizations, Prescriptions</li>
            <li>
              Tracks — Track Anything (
              <a href="https://www.open-emr.org/wiki/index.php/Track_Anything_Form" target="_blank" rel="noopener noreferrer">
                wiki
              </a>
              )
            </li>
          </ul>
          <p className="text-muted mb-0">
            In this React dashboard, many of these areas are being migrated from legacy frames; cards here mirror the
            modern summary view where FHIR data is available.
          </p>
        </div>
      </div>
    </>
  );
}
