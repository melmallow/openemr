import { useMemo, useState } from 'react';
import { createPortal } from 'react-dom';
import { useQuery } from '@tanstack/react-query';
import { ApiRequestError } from '../api/client';
import { fetchVitals, type FhirObservation } from '../api/fhir';

interface VitalsCardProps {
  patientId: string;
  collapsed: boolean;
  onToggleCollapse: () => void;
  onEdit?: () => void;
}

const VITAL_SIGNS_PANEL_LOINC = '85353-1';

const VITAL_SLOTS: Array<{ label: string; loincs: string[]; unit?: string }> = [
  { label: 'BP',      loincs: ['85354-9', '55284-4'] },
  { label: 'HR',      loincs: ['8867-4'], unit: 'bpm' },
  { label: 'Temp',    loincs: ['8310-5'] },
  { label: 'Weight',  loincs: ['29463-7'] },
  { label: 'Height',  loincs: ['8302-2'] },
  { label: 'BMI',     loincs: ['39156-5'] },
  { label: 'O₂ Sat', loincs: ['59408-5', '2708-6'], unit: '%' },
  { label: 'Resp',    loincs: ['9279-1'], unit: '/min' },
];

function cleanUnit(raw: string): string {
  return raw
    .replace(/mm\[Hg\]/gi, 'mmHg')
    .replace(/in_i|\[in_i\]/gi, 'in')
    .replace(/\[lb_av\]/gi, 'lb')
    .replace(/lb_av/gi, 'lb')
    .replace(/degF/gi, '°F')
    .replace(/degC/gi, '°C')
    .replace(/kg\/m2/gi, 'kg/m²')
    .trim();
}

function primaryLoinc(obs: FhirObservation): string | null {
  const codings = obs.code?.coding ?? [];
  const loinc = codings.find(
    (c) => c.system?.toLowerCase().includes('loinc') || /^\d+-\d+$/.test(c.code ?? ''),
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

function obsDate(obs: FhirObservation): string {
  const iso = obs.effectiveDateTime ?? obs.effectivePeriod?.start ?? '';
  return iso.slice(0, 10);
}

function sortBPComponents(components: NonNullable<FhirObservation['component']>) {
  const rank = (code?: string) => (code === '8480-6' ? 0 : code === '8462-4' ? 1 : 2);
  return [...components].sort(
    (a, b) => rank(a.code?.coding?.[0]?.code) - rank(b.code?.coding?.[0]?.code),
  );
}

function getObsValue(obs: FhirObservation, unitOverride?: string): string {
  if (obs.valueString) return obs.valueString;
  if (obs.component?.length) {
    const ordered = primaryLoinc(obs) === '85354-9' ? sortBPComponents(obs.component) : obs.component;
    const parts = ordered.map((c) =>
      c.valueQuantity?.value != null ? String(c.valueQuantity.value) : '—',
    );
    const raw = ordered[0]?.valueQuantity?.unit ?? '';
    const unit = unitOverride ?? cleanUnit(raw);
    return `${parts.join('/')}${unit ? ' ' + unit : ''}`.trim();
  }
  if (obs.valueQuantity?.value != null) {
    const raw = obs.valueQuantity.unit ?? '';
    const unit = unitOverride ?? cleanUnit(raw);
    return `${obs.valueQuantity.value}${unit ? ' ' + unit : ''}`.trim();
  }
  return '—';
}

function formatDateShort(iso: string): string {
  if (!iso) return '';
  const [, m, d] = iso.split('-');
  const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
  return `${months[parseInt(m) - 1]} ${parseInt(d)}`;
}

// ---- Range status --------------------------------------------------------

type RangeStatus = 'normal' | 'warning' | 'critical';

interface RangeCheck {
  /** Return 'normal', 'warning', or 'critical' given the primary numeric value. */
  check: (value: number) => RangeStatus;
}

const RANGE_CHECKS: Partial<Record<string, RangeCheck>> = {
  // Heart rate: bradycardia < 50 or tachycardia > 110 = critical; 50-59 or 101-110 = warning
  '8867-4': {
    check: (v) =>
      v < 50 || v > 110 ? 'critical' : v < 60 || v > 100 ? 'warning' : 'normal',
  },
  // Temperature (°F): hypothermia < 96 or fever ≥ 103 = critical; 96-97 or 99.5-102.9 = warning
  '8310-5': {
    check: (v) =>
      v < 96 || v >= 103 ? 'critical' : v < 97 || v >= 99.5 ? 'warning' : 'normal',
  },
  // O₂ saturation: < 90 = critical; 90-94 = warning; ≥ 95 = normal
  '59408-5': { check: (v) => (v < 90 ? 'critical' : v < 95 ? 'warning' : 'normal') },
  '2708-6':  { check: (v) => (v < 90 ? 'critical' : v < 95 ? 'warning' : 'normal') },
  // Respiratory rate: < 10 or > 24 = critical; 10-11 or 21-24 = warning
  '9279-1': {
    check: (v) =>
      v < 10 || v > 24 ? 'critical' : v < 12 || v > 20 ? 'warning' : 'normal',
  },
  // BMI: < 16 or ≥ 40 = critical; 16-18.4 or 30-39.9 = warning
  '39156-5': {
    check: (v) =>
      v < 16 || v >= 40 ? 'critical' : v < 18.5 || v >= 30 ? 'warning' : 'normal',
  },
};

/** Return a short clinical label for a flagged value. */
function clinicalLabel(slot: typeof VITAL_SLOTS[number], obs: FhirObservation): string {
  const v = getPrimaryNumeric(obs);
  switch (slot.label) {
    case 'BP': {
      const ordered = obs.component ? sortBPComponents(obs.component) : [];
      const sys = ordered.find((c) => c.code?.coding?.[0]?.code === '8480-6')?.valueQuantity?.value;
      if (sys == null) return 'Abnormal';
      if (sys >= 180) return 'Hypertensive Crisis';
      if (sys >= 140) return 'Stage 2 Hypertension';
      if (sys >= 130) return 'Stage 1 Hypertension';
      return 'Elevated';
    }
    case 'HR':
      if (v == null) return 'Abnormal';
      if (v > 110) return 'Tachycardia';
      if (v > 100) return 'Borderline Tachycardia';
      if (v < 50)  return 'Severe Bradycardia';
      return 'Bradycardia';
    case 'Temp':
      if (v == null) return 'Abnormal';
      if (v >= 103) return 'High Fever';
      if (v >= 99.5) return 'Fever';
      if (v < 96)  return 'Hypothermia';
      return 'Low Temp';
    case 'O₂ Sat':
      if (v == null) return 'Abnormal';
      return v < 90 ? 'Severe Hypoxia' : 'Hypoxia';
    case 'Resp':
      if (v == null) return 'Abnormal';
      if (v > 24) return 'Tachypnea';
      if (v < 10) return 'Bradypnea';
      if (v > 20) return 'Borderline Tachypnea';
      return 'Borderline Bradypnea';
    case 'BMI':
      if (v == null) return 'Abnormal';
      if (v >= 40)   return 'Obese III';
      if (v >= 35)   return 'Obese II';
      if (v >= 30)   return 'Obese I';
      if (v < 16)    return 'Severe Underweight';
      return 'Underweight';
    default:
      return 'Abnormal';
  }
}

/** Evaluate BP (systolic & diastolic separately, return worst). */
function bpStatus(obs: FhirObservation): RangeStatus {
  if (!obs.component?.length) return 'normal';
  const ordered = sortBPComponents(obs.component);
  const sys = ordered.find((c) => c.code?.coding?.[0]?.code === '8480-6')?.valueQuantity?.value;
  const dia = ordered.find((c) => c.code?.coding?.[0]?.code === '8462-4')?.valueQuantity?.value;
  const statuses: RangeStatus[] = [];
  if (sys != null) {
    statuses.push(
      sys >= 180 ? 'critical' : sys >= 130 ? 'warning' : 'normal',
    );
  }
  if (dia != null) {
    statuses.push(
      dia >= 120 ? 'critical' : dia >= 80 ? 'warning' : 'normal',
    );
  }
  if (statuses.includes('critical')) return 'critical';
  if (statuses.includes('warning')) return 'warning';
  return 'normal';
}

function getRangeStatus(obs: FhirObservation, slot: typeof VITAL_SLOTS[number]): RangeStatus {
  const loinc = primaryLoinc(obs);
  if (slot.loincs.includes('85354-9') || slot.loincs.includes('55284-4')) {
    return bpStatus(obs);
  }
  if (!loinc) return 'normal';
  const checker = RANGE_CHECKS[loinc];
  if (!checker) return 'normal';
  const v = getPrimaryNumeric(obs);
  if (v == null) return 'normal';
  return checker.check(v);
}

const STATUS_COLORS: Record<RangeStatus, string> = {
  normal:   '#111',
  warning:  '#f97316',
  critical: '#dc2626',
};

// ---- BMI visual bar --------------------------------------------------------

const BMI_ZONES = [
  { label: 'Under', max: 18.5, color: '#60a5fa' },   // blue
  { label: 'Normal', max: 25,   color: '#4ade80' },   // green
  { label: 'Over',   max: 30,   color: '#fbbf24' },   // amber
  { label: 'Obese',  max: 45,   color: '#f87171' },   // red
];

const BMI_MIN = 13;
const BMI_MAX = 45;

function bmiRangeLabel(bmi: number): string {
  if (bmi < 18.5) return 'Underweight';
  if (bmi < 25)   return 'Normal';
  if (bmi < 30)   return 'Overweight';
  if (bmi < 35)   return 'Obese I';
  if (bmi < 40)   return 'Obese II';
  return 'Obese III';
}

function BmiBar({ bmi }: { bmi: number }) {
  const total = BMI_MAX - BMI_MIN;
  const pct = Math.min(1, Math.max(0, (bmi - BMI_MIN) / total)) * 100;
  const label = bmiRangeLabel(bmi);

  return (
    <div style={{ marginTop: '4px' }}>
      {/* Segmented bar */}
      <div style={{ position: 'relative', display: 'flex', height: '6px', borderRadius: '3px', overflow: 'visible' }}>
        {BMI_ZONES.map((zone, i) => {
          const start = i === 0 ? BMI_MIN : BMI_ZONES[i - 1].max;
          const end = zone.max;
          const w = ((end - start) / total) * 100;
          return (
            <div
              key={zone.label}
              style={{
                width: `${w}%`,
                height: '6px',
                backgroundColor: zone.color,
                borderRadius: i === 0 ? '3px 0 0 3px' : i === BMI_ZONES.length - 1 ? '0 3px 3px 0' : '0',
              }}
            />
          );
        })}
        {/* Marker */}
        <div
          style={{
            position: 'absolute',
            left: `${pct}%`,
            top: '-3px',
            transform: 'translateX(-50%)',
            width: '3px',
            height: '12px',
            backgroundColor: '#1e293b',
            borderRadius: '1px',
          }}
        />
      </div>
      {/* Range label */}
      <div style={{ fontSize: '0.65rem', color: '#888', marginTop: '3px' }}>{label}</div>
    </div>
  );
}

// ---- Trend arrows --------------------------------------------------------

/** Extract the primary numeric value from an observation (uses systolic for BP). */
function getPrimaryNumeric(obs: FhirObservation): number | null {
  if (obs.component?.length) {
    const ordered = primaryLoinc(obs) === '85354-9' ? sortBPComponents(obs.component) : obs.component;
    return ordered[0]?.valueQuantity?.value ?? null;
  }
  return obs.valueQuantity?.value ?? null;
}

type Trend = 'up' | 'down' | 'same';

function computeTrend(curr: FhirObservation | undefined, prev: FhirObservation | undefined): Trend | null {
  if (!curr || !prev) return null;
  const a = getPrimaryNumeric(curr);
  const b = getPrimaryNumeric(prev);
  if (a == null || b == null) return null;
  const diff = a - b;
  if (Math.abs(diff) < 0.01) return 'same';
  return diff > 0 ? 'up' : 'down';
}

function TrendArrow({
  trend,
  prevObs,
  prevDate,
  slot,
}: {
  trend: Trend | null;
  prevObs: FhirObservation | undefined;
  prevDate: string | null;
  slot: typeof VITAL_SLOTS[number];
}) {
  const [mousePos, setMousePos] = useState<{ x: number; y: number } | null>(null);

  if (!trend) return null;

  const prevValue = prevObs ? getObsValue(prevObs, slot.unit) : null;
  const dateLabel = prevDate ? formatDateShort(prevDate) : '';
  const dirLabel = trend === 'up' ? 'Increased' : trend === 'down' ? 'Decreased' : 'Unchanged';
  const tooltip = prevValue && dateLabel
    ? `${dirLabel} from ${prevValue} on ${dateLabel}`
    : dirLabel;

  const arrow = trend === 'up' ? '↑' : trend === 'down' ? '↓' : '→';
  const color = trend === 'same' ? '#bbb' : '#94a3b8';

  return (
    <span style={{ display: 'inline-flex', alignItems: 'center', marginLeft: '4px' }}>
      <span
        style={{ fontSize: '0.7rem', color, cursor: 'help' }}
        onMouseEnter={(e) => setMousePos({ x: e.clientX, y: e.clientY })}
        onMouseMove={(e) => setMousePos({ x: e.clientX, y: e.clientY })}
        onMouseLeave={() => setMousePos(null)}
      >
        {arrow}
      </span>
      {mousePos && createPortal(
        <span
          style={{
            position: 'fixed',
            top: mousePos.y - 36,
            left: mousePos.x,
            transform: 'translateX(-50%)',
            background: '#1e293b',
            color: '#fff',
            fontSize: '0.72rem',
            fontWeight: 400,
            whiteSpace: 'nowrap',
            padding: '4px 8px',
            borderRadius: '4px',
            pointerEvents: 'none',
            zIndex: 9999,
          }}
        >
          {tooltip}
        </span>,
        document.body,
      )}
    </span>
  );
}

// ---- SVG Trend Charts ----------------------------------------------------

const CW = 260; const CH = 115;
const CP = { t: 20, r: 14, b: 26, l: 32 };
const CIW = CW - CP.l - CP.r;

interface ChartPoint { date: string; value: number | null; }

interface VitalChartProps {
  title: string;
  unit: string;
  series: ChartPoint[];
  series2?: ChartPoint[];
  series2Label?: string;
  color?: string;
  color2?: string;
  normalMin?: number;
  normalMax?: number;
  statusFn?: (v: number) => RangeStatus;
  chartHeight?: number;
  yPadding?: number;
}

function VitalChart({ title, unit, series, series2, series2Label, color = '#1d4ed8', color2 = '#7c3aed', normalMin, normalMax, statusFn, chartHeight = CH, yPadding }: VitalChartProps) {
  const ciH = chartHeight - CP.t - CP.b;
  const pts  = [...series].reverse();
  const pts2 = series2 ? [...series2].reverse() : [];
  const n    = pts.length;

  const allV = [
    ...pts.filter(p => p.value != null).map(p => p.value!),
    ...pts2.filter(p => p.value != null).map(p => p.value!),
  ];

  const innerPad = 8;
  const toX = (i: number) => n <= 1 ? CP.l + CIW / 2 : CP.l + innerPad + (i / (n - 1)) * (CIW - 2 * innerPad);

  if (allV.length === 0) {
    return (
      <div style={{ padding: '12px', backgroundColor: '#fff', borderRadius: '8px', border: '1px solid #e2e8f0', minHeight: '140px', display: 'flex', flexDirection: 'column', alignItems: 'center', justifyContent: 'center' }}>
        <div style={{ fontWeight: 700, fontSize: '0.82rem', color: '#1e293b', marginBottom: '6px' }}>{title}</div>
        <div style={{ color: '#cbd5e1', fontSize: '0.75rem' }}>No data available</div>
      </div>
    );
  }

  const dMin = Math.min(...allV);
  const dMax = Math.max(...allV);
  const rMin = normalMin != null ? Math.min(dMin, normalMin) : dMin;
  const rMax = normalMax != null ? Math.max(dMax, normalMax) : dMax;
  const buf  = yPadding ?? ((rMax - rMin) * 0.22 || 5);
  const yMin = rMin - buf;
  const yMax = rMax + buf;
  const toY  = (v: number) => CP.t + ciH - ((v - yMin) / Math.max(yMax - yMin, 0.001)) * ciH;

  const buildPath = (points: ChartPoint[]) =>
    points.map((p, i) => p.value != null
      ? `${i === 0 || points.slice(0, i).every(q => q.value == null) ? 'M' : 'L'} ${toX(i).toFixed(1)} ${toY(p.value).toFixed(1)}`
      : null,
    ).filter(Boolean).join(' ');

  const yTicks = [0, 1/3, 2/3, 1].map(t => yMin + t * (yMax - yMin));
  const fmt    = (v: number) => Number.isInteger(v) ? String(v) : v.toFixed(1);

  return (
    <div style={{ padding: '10px 12px', backgroundColor: '#fff', borderRadius: '8px', border: '1px solid #e2e8f0' }}>
      <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'baseline', marginBottom: '2px' }}>
        <span style={{ fontWeight: 700, fontSize: '0.82rem', color: '#1e293b' }}>{title}</span>
        <span style={{ fontSize: '0.68rem', color: '#94a3b8' }}>{unit}</span>
      </div>
      {series2Label && (
        <div style={{ display: 'flex', gap: '10px', marginBottom: '3px', fontSize: '0.65rem', color: '#64748b' }}>
          <span style={{ display: 'flex', alignItems: 'center', gap: '3px' }}>
            <span style={{ display: 'inline-block', width: '14px', height: '2px', backgroundColor: color, borderRadius: '1px' }} />
            Systolic
          </span>
          <span style={{ display: 'flex', alignItems: 'center', gap: '3px' }}>
            <span style={{ display: 'inline-block', width: '14px', height: '2px', backgroundColor: color2, borderRadius: '1px', opacity: 0.75 }} />
            {series2Label}
          </span>
        </div>
      )}
      <svg viewBox={`0 0 ${CW} ${chartHeight}`} width="100%" style={{ overflow: 'visible', display: 'block' }}>
        {/* Normal range band */}
        {normalMin != null && normalMax != null && (
          <rect x={CP.l} y={toY(normalMax)} width={CIW} height={toY(normalMin) - toY(normalMax)} fill="#dcfce7" opacity={0.5} />
        )}
        {/* Grid lines + y-axis labels */}
        {yTicks.map((v, ti) => (
          <g key={ti}>
            <line x1={CP.l} y1={toY(v)} x2={CP.l + CIW} y2={toY(v)} stroke="#f1f5f9" strokeWidth={1} />
            <text x={CP.l - 3} y={toY(v) + 3} fontSize={7} fill="#94a3b8" textAnchor="end">{Math.round(v)}</text>
          </g>
        ))}
        {/* Axes */}
        <line x1={CP.l} y1={CP.t} x2={CP.l} y2={CP.t + ciH} stroke="#e2e8f0" strokeWidth={1} />
        <line x1={CP.l} y1={CP.t + ciH} x2={CP.l + CIW} y2={CP.t + ciH} stroke="#e2e8f0" strokeWidth={1} />
        {/* Lines */}
        {buildPath(pts)  && <path d={buildPath(pts)}  fill="none" stroke={color}  strokeWidth={2} strokeLinecap="round" strokeLinejoin="round" />}
        {buildPath(pts2) && <path d={buildPath(pts2)} fill="none" stroke={color2} strokeWidth={2} strokeLinecap="round" strokeLinejoin="round" opacity={0.75} />}
        {/* Series 1 dots + value labels */}
        {pts.map((p, i) => {
          if (p.value == null) return null;
          const cx = toX(i); const cy = toY(p.value);
          const st = statusFn ? statusFn(p.value) : 'normal';
          const dc = st === 'critical' ? '#dc2626' : st === 'warning' ? '#f97316' : color;
          const anchor = i === 0 ? 'start' : i === n - 1 ? 'end' : 'middle';
          return (
            <g key={i}>
              <circle cx={cx} cy={cy} r={3.5} fill="#fff" stroke={dc} strokeWidth={2} />
              <text x={cx} y={cy - 7} fontSize={7.5} fill={dc} textAnchor={anchor} fontWeight="700">{fmt(p.value)}</text>
            </g>
          );
        })}
        {/* Series 2 dots + value labels */}
        {pts2.map((p, i) => {
          if (p.value == null) return null;
          const cx = toX(i); const cy = toY(p.value);
          const anchor = i === 0 ? 'start' : i === pts2.length - 1 ? 'end' : 'middle';
          return (
            <g key={i}>
              <circle cx={cx} cy={cy} r={3} fill="#fff" stroke={color2} strokeWidth={1.5} opacity={0.85} />
              <text x={cx} y={cy - 7} fontSize={7} fill={color2} textAnchor={anchor} opacity={0.85}>{fmt(p.value)}</text>
            </g>
          );
        })}
        {/* X-axis date labels */}
        {pts.map((p, i) => {
          const anchor = i === 0 ? 'start' : i === n - 1 ? 'end' : 'middle';
          return (
            <text key={i} x={toX(i)} y={chartHeight - 2} fontSize={7} fill="#94a3b8" textAnchor={anchor}>
              {formatDateShort(p.date)}
            </text>
          );
        })}
      </svg>
    </div>
  );
}

function TrendsTab({ visitDates, byDateAndLoinc }: { visitDates: string[]; byDateAndLoinc: Map<string, Map<string, FhirObservation>> }) {
  const series = (loincs: string[]): ChartPoint[] =>
    visitDates.map(date => {
      const obs = loincs.map(l => byDateAndLoinc.get(date)?.get(l)).find(Boolean);
      return { date, value: obs ? getPrimaryNumeric(obs) : null };
    });

  const bpSystolic: ChartPoint[] = visitDates.map(date => {
    const obs = ['85354-9', '55284-4'].map(l => byDateAndLoinc.get(date)?.get(l)).find(Boolean);
    if (!obs?.component) return { date, value: null };
    const c = sortBPComponents(obs.component).find(c => c.code?.coding?.[0]?.code === '8480-6');
    return { date, value: c?.valueQuantity?.value ?? null };
  });

  const bpDiastolic: ChartPoint[] = visitDates.map(date => {
    const obs = ['85354-9', '55284-4'].map(l => byDateAndLoinc.get(date)?.get(l)).find(Boolean);
    if (!obs?.component) return { date, value: null };
    const c = sortBPComponents(obs.component).find(c => c.code?.coding?.[0]?.code === '8462-4');
    return { date, value: c?.valueQuantity?.value ?? null };
  });

  return (
    <div style={{ padding: '16px' }}>
      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(2, 1fr)', gap: '12px' }}>
        <VitalChart
          title="Blood Pressure" unit="mmHg"
          series={bpSystolic} series2={bpDiastolic} series2Label="Diastolic"
          color="#1d4ed8" color2="#7c3aed"
          statusFn={v => v >= 180 ? 'critical' : v >= 130 ? 'warning' : 'normal'}
          chartHeight={160}
        />
        <VitalChart title="Weight" unit="lb" series={series(['29463-7'])} color="#7c3aed" chartHeight={160} yPadding={20} />
        <VitalChart title="Heart Rate" unit="bpm" series={series(['8867-4'])} color="#0891b2"
          normalMin={60} normalMax={100} statusFn={v => v < 50 || v > 110 ? 'critical' : v < 60 || v > 100 ? 'warning' : 'normal'} />
        <VitalChart title="BMI" unit="kg/m²" series={series(['39156-5'])} color="#059669"
          normalMin={18.5} normalMax={25} statusFn={v => v < 16 || v >= 40 ? 'critical' : v < 18.5 || v >= 30 ? 'warning' : 'normal'} />
        <VitalChart title="Temperature" unit="°F" series={series(['8310-5'])} color="#d97706"
          normalMin={97} normalMax={99.5} statusFn={v => v < 96 || v >= 103 ? 'critical' : v < 97 || v >= 99.5 ? 'warning' : 'normal'} />
        <VitalChart title="O₂ Saturation" unit="%" series={series(['59408-5', '2708-6'])} color="#0284c7"
          normalMin={95} normalMax={100} statusFn={v => v < 90 ? 'critical' : v < 95 ? 'warning' : 'normal'} />
        <VitalChart title="Respiration" unit="/min" series={series(['9279-1'])} color="#0f766e"
          normalMin={12} normalMax={20} statusFn={v => v < 10 || v > 24 ? 'critical' : v < 12 || v > 20 ? 'warning' : 'normal'} />
      </div>
    </div>
  );
}

// ---- History Modal --------------------------------------------------------

interface HistoryModalProps {
  visitDates: string[];
  byDateAndLoinc: Map<string, Map<string, FhirObservation>>;
  onClose: () => void;
}

function HistoryModal({ visitDates, byDateAndLoinc, onClose }: HistoryModalProps) {
  const [tab, setTab] = useState<'trends' | 'table'>('trends');

  return createPortal(
    <>
      <div onClick={onClose} style={{ position: 'fixed', inset: 0, backgroundColor: 'rgba(0,0,0,0.5)', zIndex: 1040 }} />
      <div style={{
        position: 'fixed', top: '50%', left: '50%',
        transform: 'translate(-50%, -50%)',
        zIndex: 1050, backgroundColor: '#f8fafc',
        borderRadius: '10px', boxShadow: '0 12px 40px rgba(0,0,0,0.25)',
        width: '920px', maxWidth: 'calc(95vw - 48px)', maxHeight: 'calc(90vh - 48px)',
        margin: '24px', display: 'flex', flexDirection: 'column',
      }}>
        {/* Header */}
        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', padding: '16px 20px', borderBottom: '1px solid #e2e8f0', backgroundColor: '#fff', borderRadius: '10px 10px 0 0', flexShrink: 0 }}>
          <span style={{ fontWeight: 700, fontSize: '1.05rem', color: '#1e293b' }}>Vitals History</span>
          <button onClick={onClose} style={{ background: 'none', border: 'none', fontSize: '1.5rem', color: '#94a3b8', cursor: 'pointer', lineHeight: 1, padding: '0 4px' }}>×</button>
        </div>
        {/* Tabs */}
        <div style={{ display: 'flex', borderBottom: '1px solid #e2e8f0', backgroundColor: '#fff', padding: '0 20px', flexShrink: 0 }}>
          {(['trends', 'table'] as const).map(t => (
            <button key={t} onClick={() => setTab(t)} style={{
              background: 'none', border: 'none', padding: '10px 18px',
              fontSize: '0.85rem', fontWeight: tab === t ? 700 : 400,
              color: tab === t ? '#1d4ed8' : '#64748b',
              borderBottom: `2px solid ${tab === t ? '#1d4ed8' : 'transparent'}`,
              cursor: 'pointer', marginBottom: '-1px',
            }}>
              {t === 'trends' ? '📈 Trends' : '📋 Table'}
            </button>
          ))}
        </div>
        {/* Content */}
        <div style={{ overflowY: 'auto', flex: 1, scrollbarGutter: 'stable' } as React.CSSProperties}>
          {tab === 'trends'
            ? <TrendsTab visitDates={visitDates} byDateAndLoinc={byDateAndLoinc} />
            : (
              <div style={{ padding: '16px' }}>
                <table style={{ width: '100%', fontSize: '0.85rem', borderCollapse: 'collapse' }}>
                  <thead>
                    <tr>
                      <th style={{ padding: '10px 16px', textAlign: 'left', fontWeight: 700, color: '#fff', backgroundColor: 'rgb(29, 78, 216)', borderBottom: '2px solid rgb(29, 78, 216)', borderRight: '2px solid rgba(255,255,255,0.2)', position: 'sticky', top: 0, width: '140px' }}>Vital</th>
                      {visitDates.map(date => (
                        <th key={date} style={{ padding: '10px 14px', textAlign: 'right', fontWeight: 600, color: '#fff', backgroundColor: 'rgb(29, 78, 216)', borderBottom: '2px solid rgb(29, 78, 216)', whiteSpace: 'nowrap', position: 'sticky', top: 0 }}>
                          {formatDateShort(date)}
                        </th>
                      ))}
                    </tr>
                  </thead>
                  <tbody>
                    {VITAL_SLOTS.map((slot, si) => (
                      <tr key={slot.label} style={{ backgroundColor: si % 2 === 0 ? '#fff' : '#f8fafc' }}>
                        <td style={{ padding: '10px 16px', fontWeight: 700, color: '#1e293b', backgroundColor: si % 2 === 0 ? '#f1f5f9' : '#e8edf5', borderBottom: '1px solid #e2e8f0', borderRight: '2px solid #cbd5e1', whiteSpace: 'nowrap' }}>{slot.label}</td>
                        {visitDates.map(date => {
                          const obs = slot.loincs.map(l => byDateAndLoinc.get(date)?.get(l)).find(Boolean);
                          const val = obs ? getObsValue(obs, slot.unit) : '—';
                          const status: RangeStatus = obs && val !== '—' ? getRangeStatus(obs, slot) : 'normal';
                          return (
                            <td key={date} style={{ padding: '10px 14px', textAlign: 'right', color: val === '—' ? '#cbd5e1' : STATUS_COLORS[status], fontWeight: status !== 'normal' && val !== '—' ? 700 : 400, borderBottom: '1px solid #f1f5f9' }}>
                              {val}
                            </td>
                          );
                        })}
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )
          }
        </div>
      </div>
    </>,
    document.body,
  );
}

// ---- Main Card -----------------------------------------------------------

// ---- Flag Badge with tooltip ---------------------------------------------

interface FlagBadgeProps {
  flagCount: number;
  worstStatus: RangeStatus;
  flaggedItems: Array<{ label: string; value: string; status: RangeStatus; clinical: string }>;
}

function FlagBadge({ flagCount, worstStatus, flaggedItems }: FlagBadgeProps) {
  const [mousePos, setMousePos] = useState<{ x: number; y: number } | null>(null);
  const isCritical = worstStatus === 'critical';

  return (
    <span style={{ position: 'relative', display: 'inline-flex' }}>
      <span
        onMouseEnter={(e) => setMousePos({ x: e.clientX, y: e.clientY })}
        onMouseMove={(e) => setMousePos({ x: e.clientX, y: e.clientY })}
        onMouseLeave={() => setMousePos(null)}
        style={{
          fontSize: '0.7rem',
          fontWeight: 600,
          backgroundColor: isCritical ? '#fef2f2' : '#fffbeb',
          color: isCritical ? '#dc2626' : '#b45309',
          border: `1px solid ${isCritical ? '#fecaca' : '#fde68a'}`,
          borderRadius: '999px',
          padding: '2px 8px',
          display: 'flex',
          alignItems: 'center',
          gap: '4px',
          whiteSpace: 'nowrap',
          cursor: 'default',
        }}
      >
        <i className="fas fa-exclamation-circle" style={{ fontSize: '0.6rem' }} />
        {flagCount} flagged
      </span>

      {mousePos && createPortal(
        <div
          style={{
            position: 'fixed',
            top: mousePos.y - 12,
            right: window.innerWidth - mousePos.x + 8,
            transform: 'translateY(-100%)',
            backgroundColor: '#1e293b',
            color: '#f8fafc',
            borderRadius: '6px',
            padding: '10px 12px',
            fontSize: '0.75rem',
            lineHeight: '1.5',
            pointerEvents: 'none',
            zIndex: 9999,
            minWidth: '200px',
            boxShadow: '0 4px 16px rgba(0,0,0,0.3)',
          }}
        >
          <div style={{ fontWeight: 700, marginBottom: '6px', color: '#e2e8f0', borderBottom: '1px solid #334155', paddingBottom: '4px' }}>
            Abnormal Values
          </div>
          {flaggedItems.map((item) => (
            <div key={item.label} style={{ display: 'flex', justifyContent: 'space-between', gap: '16px', marginBottom: '3px' }}>
              <span style={{ display: 'flex', alignItems: 'center', gap: '5px' }}>
                <span style={{
                  display: 'inline-block', width: '6px', height: '6px', borderRadius: '50%',
                  backgroundColor: STATUS_COLORS[item.status], flexShrink: 0,
                }} />
                <span style={{ color: '#fff' }}>{item.label}</span>
              </span>
              <span style={{ textAlign: 'right' }}>
                <span style={{ fontWeight: 600, color: STATUS_COLORS[item.status] }}>{item.value}</span>
                <span style={{ color: '#fff', marginLeft: '6px' }}>— {item.clinical}</span>
              </span>
            </div>
          ))}
        </div>,
        document.body,
      )}
    </span>
  );
}

// ---- Main Card -----------------------------------------------------------

export function VitalsCard({ patientId, collapsed, onToggleCollapse, onEdit: _onEdit }: VitalsCardProps) {
  const { data, isLoading, isError, error } = useQuery({
    queryKey: ['vitals', patientId],
    queryFn: () => fetchVitals(patientId),
  });

  const [historyOpen, setHistoryOpen] = useState(false);
  const [selectedDate, setSelectedDate] = useState<string | null>(null);

  const scopeHint =
    isError &&
    (error instanceof ApiRequestError
      ? error.status === 403 || error.status === 401
      : error instanceof Error && /scope/i.test(error.message));

  // Group all observations by date → LOINC → most recent obs
  const { visitDates, byDateAndLoinc } = useMemo(() => {
    const raw =
      data?.entry
        ?.map((e) => e.resource)
        .filter((r) => r.resourceType === 'Observation' && !isVitalsPanel(r)) ?? [];

    // date → loinc → best obs
    const byDate = new Map<string, Map<string, FhirObservation>>();
    for (const obs of raw) {
      const code = primaryLoinc(obs);
      if (!code) continue;
      const date = obsDate(obs);
      if (!date) continue;
      if (!byDate.has(date)) byDate.set(date, new Map());
      const loincMap = byDate.get(date)!;
      const existing = loincMap.get(code);
      if (!existing || observationInstant(obs) > observationInstant(existing)) {
        loincMap.set(code, obs);
      }
    }

    const dates = [...byDate.keys()].sort((a, b) => b.localeCompare(a)); // newest first
    return { visitDates: dates, byDateAndLoinc: byDate };
  }, [data]);

  // Auto-select the most recent date
  const activeDate = selectedDate ?? visitDates[0] ?? null;
  const activeLoincMap = activeDate ? (byDateAndLoinc.get(activeDate) ?? new Map()) : new Map();

  // Previous visit = the one right before activeDate in the sorted list
  const prevDate = useMemo(() => {
    if (!activeDate) return null;
    const idx = visitDates.indexOf(activeDate);
    return idx >= 0 && idx + 1 < visitDates.length ? visitDates[idx + 1] : null;
  }, [activeDate, visitDates]);
  const prevLoincMap = prevDate ? (byDateAndLoinc.get(prevDate) ?? new Map()) : new Map();

  // Show up to 5 date pills
  const pillDates = visitDates.slice(0, 5);

  // Staleness: how many months since the most recent vitals date?
  const stalenessMonths = useMemo(() => {
    if (!visitDates[0]) return null;
    const recorded = new Date(visitDates[0] + 'T00:00:00');
    const now = new Date();
    return (now.getFullYear() - recorded.getFullYear()) * 12 +
      (now.getMonth() - recorded.getMonth());
  }, [visitDates]);

  const isStale = stalenessMonths !== null && stalenessMonths >= 6;

  // Count abnormal vitals for the currently-viewed date and collect details
  const { flagCount, worstStatus, flaggedItems } = useMemo(() => {
    let warnings = 0;
    let criticals = 0;
    const items: Array<{ label: string; value: string; status: RangeStatus; clinical: string }> = [];
    for (const slot of VITAL_SLOTS) {
      const obs = slot.loincs.map((l) => activeLoincMap.get(l)).find(Boolean);
      if (!obs) continue;
      const value = getObsValue(obs, slot.unit);
      if (value === '—') continue;
      const status = getRangeStatus(obs, slot);
      if (status === 'critical') { criticals++; items.push({ label: slot.label, value, status, clinical: clinicalLabel(slot, obs) }); }
      else if (status === 'warning') { warnings++; items.push({ label: slot.label, value, status, clinical: clinicalLabel(slot, obs) }); }
    }
    // Sort critical first
    items.sort((a, b) => (a.status === 'critical' ? -1 : b.status === 'critical' ? 1 : 0));
    return {
      flagCount: warnings + criticals,
      worstStatus: criticals > 0 ? 'critical' : warnings > 0 ? 'warning' : 'normal',
      flaggedItems: items,
    } as { flagCount: number; worstStatus: RangeStatus; flaggedItems: typeof items };
  }, [activeLoincMap]);

  return (
    <>
      {historyOpen && (
        <HistoryModal
          visitDates={visitDates}
          byDateAndLoinc={byDateAndLoinc}
          onClose={() => setHistoryOpen(false)}
        />
      )}

      <section className="card" style={{ position: 'relative', height: '100%', overflow: 'hidden', display: 'flex', flexDirection: 'column' }}>
        <div className="card-body p-1" style={{ display: 'flex', flexDirection: 'column', flex: 1, overflow: 'hidden' }}>
          <i
            className="fas fa-chart-line fa-lg"
            style={{ position: 'absolute', top: '8px', right: '8px', cursor: 'pointer', color: '#1d4ed8' }}
            title="View trends"
            onClick={() => setHistoryOpen(true)}
          />

          {/* Header */}
          <div className="card-drag-handle d-flex align-items-center justify-content-between p-2 mb-0" style={{ cursor: 'grab' }}>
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
            <div className="d-flex align-items-center gap-1" onMouseDown={(e) => e.stopPropagation()} style={{ marginRight: '24px' }}>
              {flagCount > 0 && (
                <FlagBadge
                  flagCount={flagCount}
                  worstStatus={worstStatus}
                  flaggedItems={flaggedItems}
                />
              )}
              {isStale && (
                <span
                  title={`Last vitals recorded ${stalenessMonths} months ago`}
                  style={{
                    fontSize: '0.7rem',
                    fontWeight: 600,
                    backgroundColor: '#fff7ed',
                    color: '#c2410c',
                    border: '1px solid #fed7aa',
                    borderRadius: '999px',
                    padding: '2px 8px',
                    display: 'flex',
                    alignItems: 'center',
                    gap: '4px',
                    whiteSpace: 'nowrap',
                  }}
                >
                  <i className="fas fa-exclamation-triangle" style={{ fontSize: '0.6rem' }} />
                  {stalenessMonths}mo ago
                </span>
              )}
            </div>
          </div>

          {!collapsed && isLoading && (
            <div className="p-2 text-center">
              <div className="spinner-border spinner-border-sm" role="status" />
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
            <div style={{ display: 'flex', flexDirection: 'column', flex: 1, overflow: 'hidden' }}>

              {/* Date pills */}
              {pillDates.length > 0 && (
                <div className="px-2 pb-1 d-flex flex-wrap gap-1" style={{ marginTop: '2px' }}>
                  {pillDates.map((date) => (
                    <button
                      key={date}
                      onClick={() => setSelectedDate(date)}
                      style={{
                        fontSize: '0.72rem',
                        padding: '2px 8px',
                        borderRadius: '999px',
                        border: '1px solid',
                        borderColor: date === activeDate ? '#1d4ed8' : '#d0d5dd',
                        backgroundColor: date === activeDate ? '#1d4ed8' : '#fff',
                        color: date === activeDate ? '#fff' : '#555',
                        cursor: 'pointer',
                        fontWeight: date === activeDate ? 600 : 400,
                      }}
                    >
                      {formatDateShort(date)}
                    </button>
                  ))}
                </div>
              )}

              {/* Snapshot grid */}
              <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', flex: 1, alignContent: 'start' }}>
                {VITAL_SLOTS.map((slot) => {
                  const obs = slot.loincs.map((l) => activeLoincMap.get(l)).find(Boolean);
                  const prevObs = slot.loincs.map((l) => prevLoincMap.get(l)).find(Boolean);
                  const value = obs ? getObsValue(obs, slot.unit) : '—';
                  const missing = value === '—';
                  const trend = computeTrend(obs, prevObs);
                  const status: RangeStatus = obs && !missing ? getRangeStatus(obs, slot) : 'normal';
                  const valueColor = missing ? '#ccc' : STATUS_COLORS[status];
                  const isBmi = slot.label === 'BMI';
                  const bmiNumeric = isBmi && obs ? getPrimaryNumeric(obs) : null;
                  return (
                    <div
                      key={slot.label}
                      style={{ padding: '8px 12px', borderBottom: '1px solid #f0f0f0' }}
                    >
                      <div style={{ fontSize: '0.7rem', color: '#888', textTransform: 'uppercase', letterSpacing: '0.04em', marginBottom: '2px' }}>
                        {slot.label}
                        {status !== 'normal' && (
                          <span
                            style={{
                              display: 'inline-block',
                              width: '6px', height: '6px',
                              borderRadius: '50%',
                              backgroundColor: STATUS_COLORS[status],
                              marginLeft: '4px',
                              verticalAlign: 'middle',
                              position: 'relative', top: '-1px',
                            }}
                          />
                        )}
                      </div>
                      <div style={{ fontSize: '1rem', fontWeight: 600, color: valueColor, display: 'flex', alignItems: 'center' }}>
                        {value}
                        {!missing && prevDate && (
                          <TrendArrow
                            trend={trend}
                            prevObs={prevObs}
                            prevDate={prevDate}
                            slot={slot}
                          />
                        )}
                      </div>
                      {!missing && bmiNumeric != null && (
                        <BmiBar bmi={bmiNumeric} />
                      )}
                    </div>
                  );
                })}
              </div>

              {/* View all history link */}
              {visitDates.length > 0 && (
                <div className="px-3 py-2" style={{ borderTop: '1px solid #f0f0f0' }}>
                  <button
                    onClick={() => setHistoryOpen(true)}
                    style={{ background: 'none', border: 'none', padding: 0, color: '#1d4ed8', fontSize: '0.8rem', cursor: 'pointer' }}
                  >
                    View all history ({visitDates.length} visits) →
                  </button>
                </div>
              )}
            </div>
          )}
        </div>
      </section>
    </>
  );
}
