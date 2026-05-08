import { createContext, useContext, useMemo, type ReactNode } from 'react';

interface PatientContextValue {
  patientId: string;
}

const PatientContext = createContext<PatientContextValue | null>(null);

interface PatientProviderProps {
  patientId: string;
  children: ReactNode;
}

export function PatientProvider({ patientId, children }: PatientProviderProps) {
  const value = useMemo(() => ({ patientId }), [patientId]);
  return (
    <PatientContext.Provider value={value}>{children}</PatientContext.Provider>
  );
}

export function usePatientContext(): PatientContextValue {
  const ctx = useContext(PatientContext);
  if (ctx === null) {
    throw new Error('usePatientContext must be used within a PatientProvider');
  }
  return ctx;
}
