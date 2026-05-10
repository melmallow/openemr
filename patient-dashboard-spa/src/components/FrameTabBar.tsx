import { useNavigate, useParams, useLocation } from 'react-router-dom';

interface FrameTab {
  id: string;
  label: string;
}

interface FrameTabBarProps {
  collapsed: boolean;
  onToggleCollapse: () => void;
}

const TABS: FrameTab[] = [
  { id: 'calendar', label: 'Calendar' },
  { id: 'dashboard', label: 'Dashboard' },
  { id: 'visit-history', label: 'Visit History' },
];

const BLUE = '#1d4ed8';

function activeTabForPath(pathname: string, patientBase: string): string {
  if (pathname === patientBase || pathname === `${patientBase}/`) {
    return 'dashboard';
  }
  if (pathname.startsWith(`${patientBase}/calendar`)) {
    return 'calendar';
  }
  if (
    pathname === `${patientBase}/visit-history` ||
    pathname === `${patientBase}/visit-history/`
  ) {
    return 'visit-history';
  }
  // Issues, documents, etc. — keep Dashboard tab highlighted like the legacy chart context.
  return 'dashboard';
}

export function FrameTabBar({ collapsed, onToggleCollapse }: FrameTabBarProps) {
  const navigate = useNavigate();
  const location = useLocation();
  const { patientId } = useParams<{ patientId: string }>();
  const base = patientId ? `/patient/${patientId}` : '';

  const activeId = base ? activeTabForPath(location.pathname, base) : 'dashboard';

  const goTab = (id: string) => {
    if (!patientId) {
      return;
    }
    const b = `/patient/${patientId}`;
    if (id === 'calendar') {
      navigate(`${b}/calendar`);
    } else if (id === 'visit-history') {
      navigate(`${b}/visit-history`);
    } else {
      navigate(b);
    }
  };

  const closeTab = (id: string, e: React.MouseEvent) => {
    e.stopPropagation();
    if (id === 'dashboard' || !patientId) {
      return;
    }
    const b = `/patient/${patientId}`;
    if (id === 'calendar' && location.pathname.startsWith(`${b}/calendar`)) {
      navigate(b);
    } else if (id === 'visit-history' && location.pathname.startsWith(`${b}/visit-history`)) {
      navigate(b);
    }
  };

  return (
    /**
     * Container has a thin (1px) blue bottom border for the inactive areas.
     * The active tab has a thick (3px) top border and thin (1px) left/right borders,
     * with marginBottom: -1px to overlap the thin container border — producing the
     * effect where only the active tab's top edge is the heavy blue line.
     */
    <div
      className="d-flex align-items-end"
      style={{
        backgroundColor: '#fff',
        borderTop: 'none',
        borderBottom: `1px solid ${BLUE}`,
        paddingTop: '6px',
        paddingLeft: '2px',
      }}
    >
      {/* Collapse toggle */}
      <span
        onClick={onToggleCollapse}
        style={{
          color: '#444',
          cursor: 'pointer',
          padding: '4px 8px 6px',
          fontSize: '0.75rem',
          userSelect: 'none',
        }}
        title={collapsed ? 'Expand patient header' : 'Collapse patient header'}
      >
        {collapsed ? '▼' : '▲'}
      </span>

      {TABS.map((tab) => {
        const active = tab.id === activeId;
        return (
          <div
            key={tab.id}
            className="d-flex align-items-center"
            onClick={() => goTab(tab.id)}
            style={
              active
                ? {
                    padding: '5px 10px 6px',
                    marginBottom: '-1px',
                    marginRight: '2px',
                    cursor: 'pointer',
                    borderTop: `3px solid ${BLUE}`,
                    borderLeft: `1px solid ${BLUE}`,
                    borderRight: `1px solid ${BLUE}`,
                    borderBottom: 'none',
                    backgroundColor: '#fff',
                    fontSize: '1rem',
                    color: '#111',
                    fontWeight: '700',
                    userSelect: 'none',
                  }
                : {
                    padding: '5px 10px 6px',
                    marginRight: '2px',
                    cursor: 'pointer',
                    fontSize: '1rem',
                    color: '#666',
                    userSelect: 'none',
                  }
            }
          >
            <span>{tab.label}</span>
            <i
              className="fas fa-sync-alt fa-xs ms-2"
              style={{ color: '#aaa', cursor: 'pointer' }}
              title="Refresh"
              onClick={(e) => {
                e.stopPropagation();
                window.location.reload();
              }}
            />
            <i
              className="fas fa-lock fa-xs ms-1"
              style={{ color: '#aaa', cursor: 'pointer', fontSize: '0.6rem' }}
              title="Lock tab"
              onClick={(e) => e.stopPropagation()}
            />
            <span
              style={{
                marginLeft: '4px',
                color: '#aaa',
                cursor: tab.id === 'dashboard' ? 'default' : 'pointer',
                fontSize: '0.8rem',
                visibility: tab.id === 'dashboard' ? 'hidden' : 'visible',
              }}
              title="Close tab"
              onClick={(e) => closeTab(tab.id, e)}
              aria-hidden={tab.id === 'dashboard'}
            >
              ×
            </span>
          </div>
        );
      })}
    </div>
  );
}
