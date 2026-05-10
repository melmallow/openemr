import { useState } from 'react';
import { Outlet, useParams } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { PatientProvider } from '../context/PatientContext';
import { PatientHeader } from '../components/PatientHeader';
import { FrameTabBar } from '../components/FrameTabBar';
import { SubNav } from '../components/SubNav';
import { fetchPatient, formatPatientName } from '../api/fhir';

function HelpModal({ onClose }: { onClose: () => void }) {
  return (
    <>
      {/* Backdrop */}
      <div
        onClick={onClose}
        style={{
          position: 'fixed', inset: 0,
          backgroundColor: 'rgba(0,0,0,0.45)',
          zIndex: 1040,
        }}
      />
      {/* Modal */}
      <div
        style={{
          position: 'fixed',
          top: '50%', left: '50%',
          transform: 'translate(-50%, -50%)',
          zIndex: 1050,
          backgroundColor: '#fff',
          borderRadius: '6px',
          boxShadow: '0 8px 32px rgba(0,0,0,0.2)',
          width: '600px',
          maxWidth: '90vw',
          maxHeight: '80vh',
          overflowY: 'auto',
          padding: '32px 40px',
        }}
      >
        {/* Close button */}
        <button
          onClick={onClose}
          style={{
            position: 'absolute', top: '16px', right: '20px',
            background: 'none', border: 'none',
            fontSize: '1.4rem', color: '#888', cursor: 'pointer', lineHeight: 1,
          }}
          aria-label="Close"
        >
          ×
        </button>

        <p style={{ marginBottom: '20px', color: '#333' }}>
          The header section will reveal patient specific information across most
          pages related to the patient's medical record.
        </p>

        <p style={{ fontWeight: 700, marginBottom: '8px' }}>E-PRESCRIBING :</p>

        <p style={{ marginBottom: '12px', color: '#333' }}>
          If Ensora eRx - the electronic prescription module, is enabled the
          Ensora MedEntry and Ensora Account Status buttons will appear here.
        </p>

        <div className="d-flex gap-2 mb-3">
          <button className="btn btn-sm btn-outline-secondary">+ Ensora MedEntry</button>
          <button className="btn btn-sm btn-outline-secondary">✓ Ensora Account Status</button>
        </div>

        <p style={{ marginBottom: '12px', color: '#333' }}>
          <span style={{ color: '#e53e3e', marginRight: '6px' }}>⚠</span>
          <strong>
            You will need Administrator privileges to setup the Ensora service
            and has to be setup in conjunction with technical support from the
            Ensora eRx service.
          </strong>
        </p>

        <p style={{ marginBottom: '12px', color: '#333' }}>
          This module is subscription based and needs to be enabled from
          Administration &gt; Globals &gt; Connectors &gt; Enable Ensora eRx Service.
        </p>

        <p style={{ color: '#333' }}>
          The Ensora eRx Partner Name, Ensora eRx Name and Ensora eRx
          Password will be provided by the vendor.
        </p>
      </div>
    </>
  );
}

export function PatientLayout() {
  const { patientId } = useParams<{ patientId: string }>();
  const [headerCollapsed, setHeaderCollapsed] = useState(false);
  const [expanded, setExpanded] = useState(false);
  const [helpOpen, setHelpOpen] = useState(false);

  const { data: patient } = useQuery({
    queryKey: ['patient', patientId ?? ''],
    queryFn: () => fetchPatient(patientId!),
    enabled: !!patientId,
  });

  if (!patientId) {
    return (
      <div className="container mt-4">
        <div className="alert alert-danger">No patient ID provided.</div>
      </div>
    );
  }

  const patientName = patient ? formatPatientName(patient) : '';

  return (
    <PatientProvider patientId={patientId}>
      {helpOpen && <HelpModal onClose={() => setHelpOpen(false)} />}

      <div
        style={{
          overflow: 'hidden',
          maxHeight: headerCollapsed ? '0px' : '200px',
          opacity: headerCollapsed ? 0 : 1,
          transition: 'max-height 0.5s ease, opacity 0.4s ease',
        }}
      >
        <PatientHeader patientId={patientId} />
      </div>
      <FrameTabBar collapsed={headerCollapsed} onToggleCollapse={() => setHeaderCollapsed(c => !c)} />
      <div
        style={{
          margin: expanded ? '0 auto' : '0',
          maxWidth: expanded ? '1200px' : 'none',
          padding: expanded ? '0 40px' : '0',
          transition: 'max-width 0.4s ease, padding 0.4s ease',
        }}
      >
        {patientName && (
          <div
            className="bg-white px-3"
            style={{ fontSize: '1.25rem', padding: '20px 16px 12px' }}
          >
            <div className="d-flex justify-content-between align-items-center">
              <span style={{ fontWeight: 400 }}>
                Medical Record Dashboard - {patientName}
              </span>
              <div className="d-flex gap-3" style={{ color: '#888' }}>
                <i
                  className={`fas ${expanded ? 'fa-compress' : 'fa-expand'}`}
                  style={{ cursor: 'pointer' }}
                  title={expanded ? 'Collapse' : 'Expand'}
                  onClick={() => setExpanded(e => !e)}
                />
                <i
                  className="fas fa-question-circle"
                  style={{ cursor: 'pointer' }}
                  title="Help"
                  onClick={() => setHelpOpen(true)}
                />
              </div>
            </div>
          </div>
        )}
        <SubNav />
        <Outlet />
      </div>
    </PatientProvider>
  );
}
