import { NavLink, useParams } from 'react-router-dom';

interface SubNavItem {
  label: string;
  to: string;
}

export function SubNav() {
  const { patientId } = useParams<{ patientId: string }>();
  const base = `/patient/${patientId}`;

  const items: SubNavItem[] = [
    { label: 'Dashboard', to: base },
    { label: 'History', to: `${base}/history` },
    { label: 'Issues', to: `${base}/issues` },
    { label: 'Documents', to: `${base}/documents` },
    { label: 'Report', to: `${base}/report` },
    { label: 'Assessments', to: `${base}/assessments` },
    { label: 'Transactions', to: `${base}/transactions` },
    { label: 'Ledger', to: `${base}/ledger` },
    { label: 'External Data', to: `${base}/external-data` },
  ];

  return (
    <div className="bg-white border-bottom px-3 py-1">
      <nav style={{ fontSize: '0.9rem' }}>
        {items.map((item, i) => (
          <NavLink
            key={item.label}
            to={item.to}
            end={item.to === base}
            style={({ isActive }) => ({
              textDecoration: 'none',
              marginRight: i < items.length - 1 ? '16px' : 0,
              color: isActive ? '#212529' : '#6c757d',
              fontWeight: isActive ? 600 : 400,
            })}
          >
            {item.label}
          </NavLink>
        ))}
      </nav>
    </div>
  );
}
