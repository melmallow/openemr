import { useQuery, useQueries } from '@tanstack/react-query';
import {
  fetchCareTeams,
  fetchPractitioner,
  type FhirPractitioner,
} from '../api/fhir';

interface CareTeamCardProps {
  patientId: string;
  collapsed: boolean;
  onToggleCollapse: () => void;
  onEdit?: () => void;
}

interface Participant {
  memberType: string;
  memberId: string | undefined;
  memberDisplay: string | undefined;
  role: string | undefined;
  status: string | undefined;
}

function extractParticipants(
  data: ReturnType<typeof useQuery<Awaited<ReturnType<typeof fetchCareTeams>>>>['data'],
): Participant[] {
  const teams = data?.entry?.map((e) => e.resource) ?? [];
  const participants: Participant[] = [];

  for (const team of teams) {
    for (const p of team.participant ?? []) {
      const ref = p.member?.reference ?? '';
      const memberType = ref.split('/')[0] || 'Unknown';
      const memberId = ref.split('/')[1];
      const role =
        p.role?.[0]?.text ?? p.role?.[0]?.coding?.[0]?.display;
      participants.push({
        memberType,
        memberId,
        memberDisplay: p.member?.display,
        role,
        status: team.status,
      });
    }
  }

  return participants;
}

function formatPractitionerName(practitioner: FhirPractitioner): string {
  const name = practitioner.name?.[0];
  if (!name) {
    return 'Unknown';
  }
  if (name.text) {
    return name.text;
  }
  const given = name.given?.join(' ') ?? '';
  const family = name.family ?? '';
  if (family && given) {
    return `${family}, ${given}`;
  }
  return family || given || 'Unknown';
}

export function CareTeamCard({ patientId, collapsed, onToggleCollapse, onEdit }: CareTeamCardProps) {
  const {
    data,
    isLoading: isTeamLoading,
    isError: isTeamError,
  } = useQuery({
    queryKey: ['careTeam', patientId],
    queryFn: () => fetchCareTeams(patientId),
  });

  const participants = extractParticipants(data);

  const practitionerIds = participants
    .filter((p) => p.memberType === 'Practitioner' && p.memberId)
    .map((p) => p.memberId!);

  const uniqueIds = [...new Set(practitionerIds)];

  const practitionerQueries = useQueries({
    queries: uniqueIds.map((id) => ({
      queryKey: ['practitioner', id],
      queryFn: () => fetchPractitioner(id),
      enabled: uniqueIds.length > 0,
    })),
  });

  const practitionerMap = new Map<string, string>();
  for (let i = 0; i < uniqueIds.length; i++) {
    const query = practitionerQueries[i];
    if (query?.data) {
      practitionerMap.set(uniqueIds[i], formatPractitionerName(query.data));
    }
  }

  const isLoading =
    isTeamLoading || practitionerQueries.some((q) => q.isLoading);
  const isError = isTeamError;

  return (
    <section className="card" style={{ position: 'relative', height: '100%', overflow: 'hidden' }}>
      <div className="card-body p-1">
        <i className="fas fa-pencil-alt fa-sm" style={{ position: 'absolute', top: '8px', right: '8px', cursor: 'pointer', color: '#1d4ed8' }} title="Edit" onClick={onEdit} />
        <div className="card-drag-handle d-flex align-items-center p-2 mb-0" style={{ cursor: 'grab' }}>
          <h6 className="card-title mb-0 fw-bolder" style={{ color: '#1d4ed8' }}>
            Care Team{' '}
            <i
              className={`fas ${collapsed ? 'fa-expand' : 'fa-compress'} fa-xs`}
              style={{ cursor: 'pointer' }}
              title={collapsed ? 'Expand' : 'Collapse'}
              onMouseDown={(e) => e.stopPropagation()} onClick={onToggleCollapse}
            />
          </h6>
        </div>

        {!collapsed && isLoading && (
          <div className="p-2 text-center">
            <div
              className="spinner-border spinner-border-sm"
              role="status"
            >
              <span className="visually-hidden">Loading...</span>
            </div>
          </div>
        )}

        {!collapsed && isError && (
          <div className="p-2 text-danger">
            Failed to load care team.
          </div>
        )}

        {!collapsed && !isLoading && !isError && participants.length === 0 && (
          <div className="p-2 text-muted">Nothing Recorded</div>
        )}

        {!collapsed && !isLoading && !isError && participants.length > 0 && (
          <div className="table-responsive">
            <table className="table table-sm table-borderless mb-0">
              <thead>
                <tr>
                  <th>Member Type</th>
                  <th>Member</th>
                  <th>Role</th>
                  <th>Status</th>
                </tr>
              </thead>
              <tbody>
                {participants.map((p, idx) => {
                  const resolvedName =
                    p.memberType === 'Practitioner' && p.memberId
                      ? practitionerMap.get(p.memberId) ?? p.memberDisplay ?? 'Unknown'
                      : p.memberDisplay ?? 'Unknown';

                  return (
                    <tr key={`${p.memberId ?? idx}-${idx}`}>
                      <td>
                        <span className="badge bg-secondary">
                          {p.memberType}
                        </span>
                      </td>
                      <td>{resolvedName}</td>
                      <td>{p.role ?? '-'}</td>
                      <td>{p.status ?? '-'}</td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}
      </div>
    </section>
  );
}
