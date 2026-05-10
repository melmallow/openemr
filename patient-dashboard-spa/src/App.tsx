import { useEffect, useState, useRef, useCallback } from 'react';
import { Routes, Route, Navigate, Link, useLocation, useNavigate } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { useAuth } from 'react-oidc-context';
import { AuthProvider } from './auth/AuthProvider';
import { CallbackPage } from './auth/CallbackPage';
import { LoginPage } from './auth/LoginPage';
import { ProtectedRoute } from './auth/ProtectedRoute';
import { setTokenAccessor } from './api/client';
import { fetchSessionBridgeOnce } from './auth/sessionBridgeFlight';
import { PatientSearchPage } from './pages/PatientSearchPage';
import { PatientDashboardPage } from './pages/PatientDashboardPage';
import { PatientLayout } from './layouts/PatientLayout';
import { LegacyTabPage } from './pages/LegacyTabPage';
import { IssuesPage } from './pages/IssuesPage';
import { HistoryPage } from './pages/HistoryPage';
import { isEmbeddedMode } from './auth/oidcSettings';

const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      staleTime: 5 * 60 * 1000,
      retry: 1,
    },
  },
});

const LEGACY_BASE = import.meta.env.VITE_REST_BASE?.replace('/apis/default/api', '') ?? 'https://localhost:9300';

interface MenuItem {
  label: string;
  href?: string;
  to?: string;
  divider?: boolean;
}

interface NavDropdownProps {
  label: string;
  items: MenuItem[];
  openMenu: string | null;
  setOpenMenu: (menu: string | null) => void;
}

function NavDropdown({ label, items, openMenu, setOpenMenu }: NavDropdownProps) {
  const isOpen = openMenu === label;
  const ref = useRef<HTMLLIElement>(null);

  return (
    <li className="nav-item dropdown" ref={ref}>
      <a
        className="nav-link"
        href="#"
        role="button"
        style={{ padding: '4px 8px', color: '#000', fontWeight: 700, fontSize: '1rem', lineHeight: '22px' }}
        onClick={(e) => {
          e.preventDefault();
          setOpenMenu(isOpen ? null : label);
        }}
      >
        {label}
      </a>
      {isOpen && (
        <ul className="dropdown-menu show" style={{ minWidth: '200px' }}>
          {items.map((item, i) =>
            item.divider ? (
              <li key={i}><hr className="dropdown-divider" /></li>
            ) : item.to ? (
              <li key={i}>
                <Link className="dropdown-item" to={item.to} onClick={() => setOpenMenu(null)}>
                  {item.label}
                </Link>
              </li>
            ) : (
              <li key={i}>
                <a className="dropdown-item" href={item.href} target="_blank" rel="noopener noreferrer">
                  {item.label}
                </a>
              </li>
            )
          )}
        </ul>
      )}
    </li>
  );
}

const menuConfig: Array<{ label: string; items: MenuItem[] }> = [
  {
    label: 'Calendar',
    items: [
      { label: 'Calendar', href: `${LEGACY_BASE}/interface/main/calendar/index.php` },
    ],
  },
  {
    label: 'Finder',
    items: [
      { label: 'Patient Finder', href: `${LEGACY_BASE}/interface/patient_file/finder/patient_select.php` },
    ],
  },
  {
    label: 'Flow',
    items: [
      { label: 'Flow Board', href: `${LEGACY_BASE}/interface/patient_tracker/patient_tracker.php` },
    ],
  },
  {
    label: 'Recalls',
    items: [
      { label: 'Recall Board', href: `${LEGACY_BASE}/interface/main/messages/messages.php?go=Recalls` },
    ],
  },
  {
    label: 'Messages',
    items: [
      { label: 'Message Center', href: `${LEGACY_BASE}/interface/main/messages/messages.php` },
    ],
  },
  {
    label: 'Patient',
    items: [
      { label: 'Search / List', to: '/patients' },
      { label: 'New Patient', href: `${LEGACY_BASE}/interface/new/new.php` },
      { label: 'Summary', href: `${LEGACY_BASE}/interface/patient_file/summary/demographics.php` },
      { divider: true, label: '' },
      { label: 'Visits', href: `${LEGACY_BASE}/interface/patient_file/encounter/encounter_top.php` },
      { label: 'Records', href: `${LEGACY_BASE}/interface/patient_file/record/record.php` },
    ],
  },
  {
    label: 'Fees',
    items: [
      { label: 'Fee Sheet', href: `${LEGACY_BASE}/interface/forms/fee_sheet/new.php` },
      { label: 'Payment', href: `${LEGACY_BASE}/interface/payment/payment.php` },
      { label: 'Checkout', href: `${LEGACY_BASE}/interface/patient_file/pos_checkout.php` },
      { label: 'Billing', href: `${LEGACY_BASE}/interface/billing/billing_report.php` },
      { label: 'EDI History', href: `${LEGACY_BASE}/interface/billing/edih_main.php` },
    ],
  },
  {
    label: 'Modules',
    items: [
      { label: 'Manage Modules', href: `${LEGACY_BASE}/interface/modules/zend_modules/public/Installer` },
    ],
  },
  {
    label: 'Procedures',
    items: [
      { label: 'Orders & Results', href: `${LEGACY_BASE}/interface/orders/orders_results.php` },
      { label: 'Lab Overview', href: `${LEGACY_BASE}/interface/orders/lab_overview.php` },
      { label: 'Pending Orders', href: `${LEGACY_BASE}/interface/orders/pending_orders.php` },
      { label: 'Electronic Reports', href: `${LEGACY_BASE}/interface/orders/electronic_reports.php` },
      { label: 'Lab Documents', href: `${LEGACY_BASE}/interface/orders/lab_documents.php` },
    ],
  },
  {
    label: 'Admin',
    items: [
      { label: 'Globals', href: `${LEGACY_BASE}/interface/super/edit_globals.php` },
      { label: 'Facilities', href: `${LEGACY_BASE}/interface/usergroup/facilities.php` },
      { label: 'Users', href: `${LEGACY_BASE}/interface/usergroup/usergroup_admin.php` },
      { label: 'Practice', href: `${LEGACY_BASE}/interface/practice/index.php` },
      { divider: true, label: '' },
      { label: 'Codes', href: `${LEGACY_BASE}/interface/patient_file/encounter/superbill_custom_full.php` },
      { label: 'Layouts', href: `${LEGACY_BASE}/interface/super/edit_layout.php` },
      { label: 'Lists', href: `${LEGACY_BASE}/interface/super/edit_list.php` },
      { label: 'ACL', href: `${LEGACY_BASE}/interface/usergroup/adminacl.php` },
      { divider: true, label: '' },
      { label: 'Files', href: `${LEGACY_BASE}/interface/super/manage_document_templates.php` },
      { label: 'Backup', href: `${LEGACY_BASE}/interface/main/backup.php` },
    ],
  },
  {
    label: 'Reports',
    items: [
      { label: 'Patients', href: `${LEGACY_BASE}/interface/reports/patient_list.php` },
      { label: 'Prescriptions', href: `${LEGACY_BASE}/interface/reports/prescriptions_report.php` },
      { label: 'Referrals', href: `${LEGACY_BASE}/interface/reports/referrals_report.php` },
      { label: 'Immunizations', href: `${LEGACY_BASE}/interface/reports/immunization_report.php` },
      { divider: true, label: '' },
      { label: 'Clinical', href: `${LEGACY_BASE}/interface/reports/clinical_reports.php` },
      { label: 'Financial', href: `${LEGACY_BASE}/interface/reports/financial_summary.php` },
      { label: 'Insurance', href: `${LEGACY_BASE}/interface/reports/insurance_allocation_report.php` },
    ],
  },
  {
    label: 'Miscellaneous',
    items: [
      { label: 'Portal Activity', href: `${LEGACY_BASE}/interface/reports/portal_activity_report.php` },
      { label: 'De-Identified Data', href: `${LEGACY_BASE}/interface/de_identification_forms/de_identification_screen1.php` },
      { label: 'Audit Log', href: `${LEGACY_BASE}/interface/logview/logview.php` },
      { label: 'Other', href: `${LEGACY_BASE}/interface/main/tabs/main.php` },
    ],
  },
  {
    label: 'Popups',
    items: [
      { label: 'Issues', href: `${LEGACY_BASE}/interface/patient_file/summary/stats_full.php` },
      { label: 'Export', href: `${LEGACY_BASE}/interface/patient_file/summary/create_portallogin.php` },
      { label: 'Import', href: `${LEGACY_BASE}/interface/patient_file/ccr_import.php` },
    ],
  },
];

function Navbar() {
  const auth = useAuth();
  const location = useLocation();
  const [openMenu, setOpenMenu] = useState<string | null>(null);
  const [searchQuery, setSearchQuery] = useState('');
  const navRef = useRef<HTMLElement>(null);
  const navigate = useNavigate();

  const handleClickOutside = useCallback((e: MouseEvent) => {
    if (navRef.current && !navRef.current.contains(e.target as Node)) {
      setOpenMenu(null);
    }
  }, []);

  useEffect(() => {
    document.addEventListener('mousedown', handleClickOutside);
    return () => document.removeEventListener('mousedown', handleClickOutside);
  }, [handleClickOutside]);

  // Hide navbar in embedded mode (inside OpenEMR iframe) or when not authenticated
  if (isEmbeddedMode()) {
    return null;
  }

  if (!auth.isAuthenticated || location.pathname === '/login' || location.pathname === '/callback') {
    return null;
  }

  const handleSearch = (e: React.FormEvent) => {
    e.preventDefault();
    if (searchQuery.trim().length >= 2) {
      setOpenMenu(null);
      navigate(`/patients?q=${encodeURIComponent(searchQuery.trim())}`);
    }
  };

  return (
    <nav
      className="navbar navbar-expand"
      ref={navRef}
      style={{ background: '#fff', padding: '14px 24px 0 8px', borderBottom: 'none', boxShadow: 'none' }}
    >
      {/* OpenEMR logo on the far left, matching the original */}
      <Link to="/patients" className="me-1 d-flex align-items-center" style={{ lineHeight: 1 }}>
        <img
          src="/public/images/logos/core/menu/primary/logo.svg"
          alt="Main Menu Logo"
          height="16"
          className="d-inline-block align-middle"
        />
      </Link>

      <ul className="navbar-nav me-auto">
        {menuConfig.map((menu) => (
          <NavDropdown
            key={menu.label}
            label={menu.label}
            items={menu.items}
            openMenu={openMenu}
            setOpenMenu={setOpenMenu}
          />
        ))}
      </ul>

      {/* Search with icon button */}
      <form className="input-group input-group-sm me-3" style={{ width: '260px' }} onSubmit={handleSearch}>
        <input
          className="form-control"
          type="search"
          placeholder="Search by any demographics..."
          value={searchQuery}
          onChange={(e) => setSearchQuery(e.target.value)}
          style={{ fontSize: '0.85rem' }}
        />
        <button
          type="submit"
          className="btn btn-outline-secondary"
          style={{ padding: '0 8px' }}
        >
          <i className="fas fa-search" style={{ fontSize: '0.8rem' }} />
        </button>
      </form>

      {/* User avatar icon + dropdown chevron */}
      <div className="d-flex align-items-center" style={{ gap: '3px', cursor: 'pointer' }}
        onClick={() => auth.signoutRedirect()}
        title={`Sign out (${auth.user?.profile?.name ?? 'User'})`}
      >
        <i className="far fa-user-circle" style={{ fontSize: '2rem', color: '#666' }} />
        <i className="fas fa-caret-down" style={{ fontSize: '0.65rem', color: '#666' }} />
      </div>
    </nav>
  );
}

function AppRoutes() {
  const auth = useAuth();
  const navigate = useNavigate();
  const location = useLocation();
  const resolvedPatient = useRef(false);

  useEffect(() => {
    setTokenAccessor(() => auth.user?.access_token);
  }, [auth.user]);

  // Persist set_pid across OIDC redirects — save before auth, consume after.
  useEffect(() => {
    if (!isEmbeddedMode()) return;
    const params = new URLSearchParams(location.search);
    const setPid = params.get('set_pid');
    if (setPid) {
      sessionStorage.setItem('spa_set_pid', setPid);
      // Strip the query param so it doesn't re-trigger.
      navigate(location.pathname, { replace: true });
    }
  }, [location.search, location.pathname, navigate]);

  useEffect(() => {
    if (!isEmbeddedMode()) return;
    if (!auth.isAuthenticated || !auth.user?.access_token) return;

    const setPid = sessionStorage.getItem('spa_set_pid');

    // If set_pid was stashed, always resolve (patient selection from legacy finder).
    // Otherwise, resolve once on any path (after OIDC redirect, we may land on /patients).
    if (setPid) {
      sessionStorage.removeItem('spa_set_pid');
    } else {
      if (resolvedPatient.current) return;
    }

    resolvedPatient.current = true;

    fetchSessionBridgeOnce(auth.user.access_token, setPid ?? undefined)
      .then((result) => {
        if (result.ok && result.patientUuid) {
          navigate(`/patient/${result.patientUuid}`, { replace: true });
        } else {
          console.error('[AppRoutes] Session bridge failed or missing patientUuid', result);
        }
      })
      .catch((err) => {
        console.error('[AppRoutes] Error resolving patient from session bridge', err);
      });
  }, [auth.isAuthenticated, auth.user?.access_token, location.pathname, navigate]);

  return (
    <>
    <Navbar />
    <Routes>
      <Route path="/" element={<Navigate to="/patients" replace />} />
      <Route path="/callback" element={<CallbackPage />} />
      <Route path="/login" element={<LoginPage />} />
      <Route
        path="/patients"
        element={
          <ProtectedRoute>
            <PatientSearchPage />
          </ProtectedRoute>
        }
      />
      <Route path="/patient/:patientId" element={<ProtectedRoute><PatientLayout /></ProtectedRoute>}>
        <Route index element={<PatientDashboardPage />} />
        <Route path="issues" element={<IssuesPage />} />
        <Route path="history" element={<HistoryPage />} />
        <Route path=":tab" element={<LegacyTabPage />} />
      </Route>
    </Routes>
    </>
  );
}

function App() {
  return (
    <AuthProvider>
      <QueryClientProvider client={queryClient}>
        <AppRoutes />
      </QueryClientProvider>
    </AuthProvider>
  );
}

export default App;
