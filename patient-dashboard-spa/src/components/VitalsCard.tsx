import { useMemo } from 'react';
import { useQuery } from '@tanstack/react-query';
import { ApiRequestError } from '../api/client';
import { fetchVitals, type FhirObservation } from '../api/fhir';

interface VitalsCardProps {
  patientId: string;
  collapsed: boolean;
  onToggleCollapse: () => void;
  onEdit?: () => void;
}

/** OpenEMR emits a panel Observation (85353-1) with only hasMember links — hide it. */
const VITAL_SIGNS_PANEL_LOINC = '85353-1';

/** Fixed slots displayed in order regardless of what the API returns. */
const VITAL_SLOTS: Array<{
  label: string;
  loincs: string[];
  unit?: string; // override unit display
}> = [
  { label: 'BP',       loincs: ['85354-9', '55284-4'] },
  { label: 'HR',       loincs: ['8867-4'], unit: 'bpm' },
  { label: 'Temp',     loincs: ['8310-5'] },
  { label: 'Weight',   loincs: ['29463-7'] },
  { label: 'Height',   loincs: ['8302-2'] },
  { label: 'BMI',      loincs: ['39156-5'] },
  { label: 'O₂ Sat',  loincs: ['59408-5', '2708-6'], unit: '%' },
  { label: 'Resp',     loincs: ['9279-1'], unit: '/min' },
];

/** Normalise raw unit strings to clean display labels. */
function cleanUnit(raw: string): string {
  return raw
    .replace(/mm\[Hg\]/gi, 'mmHg')
    .replace(/in_i/gi, 'in')
    .replace(/degF/gi, '°F')
    .replace(/degC/gi, '°C')
    .replace(/kg\/m2/gi, 'kg/m²')
    .replace(/\[lb_av\]/gi, 'lb')
    .replace(/\[in_i\]/gi, 'in')
    .trim();
}

function primaryLoinc(obs: FhirObservation): string | null {
  const codings = obs.code?.coding ?? [];
  const loinc = codings.find(
    (c) =>
      (c.system?.toLowerCase().includes('loinc') ?? false) ||
      /^\d+-\d+$/.test(c.code ?? ''),
  );
  return loinc?.code ?? codings[0]?.code ?? null;
}

function isVitalsPanel(obs: FhirObservation): boolean {
  return primaryLoinc(obs) === VITAL_SIGNS_PANEL_LOINC;
}

function observationInstant(obs: FhirObservation): number {
  const iso = obs.effectiveDateTime ?? obs.effectivePeriod?.start;
  if (!iso) return 0;
  const t = Date.parse(iso);
  return Number.isNaN(t) ? 0 : t;
}

function sortBloodPressureComponents(
  components: NonNullable<FhirObservation['component']>,
): typeof components {
  const rank = (code: string | undefined) =>
    code === '8480-6' ? 0 : code === '8462-4' ? 1 : 2;
  return [...components].sort(
    (a, b) =>
      rank(a.code?.coding?.[0]?.code) - rank(b.code?.coding?.[0]?.code),
  );
}

function getObsValue(obs: FhirObservation, unitOverride?: string): string {
  if (obs.valueString) return obs.valueString;

  if (obs.component && obs.component.length > 0) {
    const ordered =
      primaryLoinc(obs) === '85354-9'
        ? sortBloodPressureComponents(obs.component)
        : obs.component;
    const parts = ordered.map((c) =>
      c.valueQuantity?.value != null ? String(c.valueQuantity.value) : '—',
    );
    const rawUnit = ordered[0]?.valueQuantity?.unit ?? '';
    const unit = unitOverride ?? cleanUnit(rawUnit);
    return `${parts.join('/')}${unit ? ' ' + unit : ''}`.trim();
  }

  if (obs.valueQuantity?.value != null) {
    const v = obs.valueQuantity.value;
    const rawUnit = obs.valueQuantity.unit ?? '';
    const unit = unitOverride ?? cleanUnit(rawUnit);
    return `${v}${unit ? ' ' + unit : ''}`.trim();
  }

  return '—';
}

function formatDate(iso?: string): string {
  if (!iso) return '';
  return iso.slice(0, 10);
}

export function VitalsCard({ patientId, collapsed, onToggleCollapse, onEdit }: VitalsCardProps) {
  const { data, isLoading, isError, error } = useQuery({
    queryKey: ['vitals', patientId],
    queryFn: () => fetchVitals(patientId),
  });

  const scopeHint =
    isError &&
    (error instanceof ApiRequestError
      ? error.status === 403 || error.status === 401
      : error instanceof Error && /scope/i.test(error.message));

  // Build a LOINC → most-recent observation map
  const byLoinc = useMemo(() => {
    const raw =
      data?.entry
        ?.map((e) => e.resource)
        .filter((r) => r.resourceType === 'Observation' && !isVitalsPanel(r)) ?? [];

    const map = new Map<string, FhirObservation>();
    for (const obs of raw) {
      const code = primaryLoinc(obs);
      if (!code) continue;
      const existing = map.get(code);
      if (!existing || observationInstant(obs) > observationInstant(existing)) {
        map.set(code, obs);
      }
    }
    return map;
  }, [data]);

  // Most recent date across all returned vitals
  const mostRecentDate = useMemo(() => {
    let latest = 0;
    for (const obs of byLoinc.values()) {
      const t = observationInstant(obs);
      if (t > latest) latest = t;
    }
    return latest
      ? formatDate(new Date(latest).toISOString())
      : null;
  }, [byLoinc]);

  return (
    <section className="card" style={{ position: 'relative', height: '100%', overflow: 'hidden' }}>
      <div className="card-body p-1">
        <i
          className="fas fa-pencil-alt fa-sm"
          style={{ position: 'absolute', top: '8px', right: '8px', cursor: 'pointer', color: '#1d4ed8' }}
          title="Edit"
          onClick={onEdit}
        />
        <div className="card-drag-handle d-flex align-items-center p-2 mb-0" style={{ cursor: 'grab' }}>
          <h6 className="card-title mb-0 fw-bolder" style={{ color: '#1d4ed8' }}>
            Vitals{' '}
            <i
              className={`fas ${collapsed ? 'fa-expand' : 'fa-compress'} fa-xs`}
              style={{ cursor: 'pointer' }}
              title={collapsed ? 'Expand' : 'Collapse'}
              onMouseDown={(e) => e.stopPropagation()}
              onClick={onToggleCollapse}
            />
          </h6>
        </div>

        {!collapsed && isLoading && (
          <div className="p-2 text-center">
            <div className="spinner-border spinner-border-sm" role="status">
              <span className="visually-hidden">Loading…</span>
            </div>
          </div>
        )}

        {!collapsed && isError && (
          <div className="p-2 text-danger small">
            <div className="fw-semibold">Failed to load vitals.</div>
            {scopeHint && (
              <div className="mt-1 text-body-secondary">
                Grant <code>user/Observation.rs</code> on your OAuth API client.
              </div>
            )}
          </div>
        )}

        {!collapsed && !isLoading && !isError && (
          <>
            {mostRecentDate && (
              <div className="px-2 pb-1" style={{ fontSize: '0.75rem', color: '#888' }}>
                Last recorded: {mostRecentDate}
              </div>
            )}
            <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '0' }}>
              {VITAL_SLOTS.map((slot) => {
                const obs = slot.loincs.map((l) => byLoinc.get(l)).find(Boolean);
                const value = obs ? getObsValue(obs, slot.unit) : '—';
                const missing = value === '—';
                return (
                  <div
                    key={slot.label}
                    style={{
                      padding: '8px 12px',
                      borderBottom: '1px solid #f0f0f0',
                    }}
                  >
                    <div style={{ fontSize: '0.7rem', color: '#888', textTransform: 'uppercase', letterSpacing: '0.04em', marginBottom: '2px' }}>
                      {slot.label}
                    </div>
                    <div style={{ fontSize: '1rem', fontWeight: 600, color: missing ? '#ccc' : '#111' }}>
                      {value}
                    </div>
                  </div>
                );
              })}
            </div>
          </>
        )}
      </div>
    </section>
  );
}
