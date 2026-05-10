import { useState } from 'react';

interface FrameTab {
  id: string;
  label: string;
  active?: boolean;
}

interface FrameTabBarProps {
  collapsed: boolean;
  onToggleCollapse: () => void;
}

const INITIAL_TABS: FrameTab[] = [
  { id: 'calendar', label: 'Calendar' },
  { id: 'dashboard', label: 'Dashboard', active: true },
  { id: 'visit-history', label: 'Visit History' },
];

const BLUE = '#1d4ed8';

export function FrameTabBar({ collapsed, onToggleCollapse }: FrameTabBarProps) {
  const [tabs, setTabs] = useState<FrameTab[]>(INITIAL_TABS);

  const closeTab = (id: string, e: React.MouseEvent) => {
    e.stopPropagation();
    setTabs(prev => {
      const idx = prev.findIndex(t => t.id === id);
      const remaining = prev.filter(t => t.id !== id);
      // If we closed the active tab, activate the nearest remaining tab
      if (prev[idx]?.active && remaining.length > 0) {
        const newActiveIdx = Math.min(idx, remaining.length - 1);
        remaining[newActiveIdx] = { ...remaining[newActiveIdx], active: true };
      }
      return remaining;
    });
  };

  const activateTab = (id: string) => {
    setTabs(prev => prev.map(t => ({ ...t, active: t.id === id })));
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

      {tabs.map((tab) => (
        <div
          key={tab.id}
          className="d-flex align-items-center"
          onClick={() => activateTab(tab.id)}
          style={
            tab.active
              ? {
                  padding: '5px 10px 6px',
                  marginBottom: '-1px',
                  marginRight: '2px',
                  cursor: 'default',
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
            onClick={(e) => { e.stopPropagation(); window.location.reload(); }}
          />
          <i
            className="fas fa-lock fa-xs ms-1"
            style={{ color: '#aaa', cursor: 'pointer', fontSize: '0.6rem' }}
            title="Lock tab"
          />
          <span
            style={{ marginLeft: '4px', color: '#aaa', cursor: 'pointer', fontSize: '0.8rem' }}
            title="Close tab"
            onClick={(e) => closeTab(tab.id, e)}
          >
            ×
          </span>
        </div>
      ))}
    </div>
  );
}
