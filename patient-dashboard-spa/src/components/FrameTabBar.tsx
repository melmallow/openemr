interface FrameTab {
  label: string;
  active?: boolean;
}

const FRAME_TABS: FrameTab[] = [
  { label: 'Calendar' },
  { label: 'Dashboard', active: true },
  { label: 'Visit History' },
];

const BLUE = '#1d4ed8';

export function FrameTabBar() {
  return (
    /**
     * The container has a 3px blue bottom border (the OpenEMR frame separator).
     * The active tab has borders on top/left/right only and a negative margin-bottom
     * of -3px so its white background overlaps and "cuts through" the blue border,
     * producing the classic folder-tab effect.
     */
    <div
      className="d-flex align-items-end"
      style={{
        backgroundColor: '#f0f0f0',
        borderBottom: `3px solid ${BLUE}`,
        paddingTop: '4px',
        paddingLeft: '2px',
      }}
    >
      {/* Collapse toggle */}
      <span
        style={{
          color: '#444',
          cursor: 'pointer',
          padding: '2px 6px 5px',
          fontSize: '0.75rem',
          userSelect: 'none',
        }}
        title="Collapse tabs"
      >
        ▲
      </span>

      {FRAME_TABS.map((tab) => (
        <div
          key={tab.label}
          className="d-flex align-items-center"
          style={
            tab.active
              ? {
                  padding: '3px 8px 4px',
                  marginBottom: '-3px',         // Overlap the 3px blue border below
                  marginRight: '2px',
                  cursor: 'default',
                  border: `1px solid ${BLUE}`,
                  borderBottom: 'none',
                  backgroundColor: '#fff',
                  fontSize: '0.875rem',
                  color: '#111',
                  fontWeight: '700',
                  userSelect: 'none',
                }
              : {
                  padding: '3px 8px 4px',
                  marginRight: '2px',
                  cursor: 'pointer',
                  fontSize: '0.875rem',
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
          />
          <i
            className="fas fa-lock fa-xs ms-1"
            style={{ color: '#aaa', cursor: 'pointer', fontSize: '0.6rem' }}
            title="Lock tab"
          />
          <span
            style={{ marginLeft: '4px', color: '#aaa', cursor: 'pointer', fontSize: '0.8rem' }}
            title="Close tab"
          >
            ×
          </span>
        </div>
      ))}
    </div>
  );
}
