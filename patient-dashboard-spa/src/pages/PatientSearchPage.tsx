import { useState, useEffect } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import {
  searchPatients,
  formatPatientName,
  extractMrn,
  type FhirPatient,
} from '../api/fhir';

function useDebounce(value: string, delay: number): string {
  const [debounced, setDebounced] = useState(value);

  useEffect(() => {
    const timer = setTimeout(() => setDebounced(value), delay);
    return () => clearTimeout(timer);
  }, [value, delay]);

  return debounced;
}

export function PatientSearchPage() {
  const [searchParams] = useSearchParams();
  const initialQuery = searchParams.get('q') ?? '';
  const [search, setSearch] = useState(initialQuery);
  const debouncedSearch = useDebounce(search, 300);
  const navigate = useNavigate();

  const {
    data: bundle,
    isLoading,
    isError,
    error,
  } = useQuery({
    queryKey: ['patient-search', debouncedSearch],
    queryFn: () => searchPatients(debouncedSearch),
    enabled: debouncedSearch.length >= 2,
  });

  const patients: FhirPatient[] =
    bundle?.entry?.map((e) => e.resource) ?? [];

  function handleSelect(patient: FhirPatient) {
    navigate(`/patient/${patient.id}`);
  }

  return (
    <div className="container mt-4" style={{ maxWidth: 720 }}>
      <h2 className="mb-3">Patient Search</h2>

      <input
        type="text"
        className="form-control form-control-lg mb-3"
        placeholder="Search patients by name..."
        value={search}
        onChange={(e) => setSearch(e.target.value)}
        autoFocus
      />

      {debouncedSearch.length < 2 && (
        <p className="text-muted">
          Type at least 2 characters to search.
        </p>
      )}

      {isLoading && (
        <div className="text-center py-4">
          <div className="spinner-border text-primary" role="status">
            <span className="visually-hidden">Loading...</span>
          </div>
        </div>
      )}

      {isError && (
        <div className="alert alert-danger" role="alert">
          Search failed: {error instanceof Error ? error.message : 'Unknown error'}
        </div>
      )}

      {!isLoading && debouncedSearch.length >= 2 && patients.length === 0 && !isError && (
        <p className="text-muted">No patients found.</p>
      )}

      {patients.length > 0 && (
        <div className="list-group">
          {patients.map((patient) => {
            const mrn = extractMrn(patient);
            return (
              <button
                key={patient.id}
                type="button"
                className="list-group-item list-group-item-action d-flex justify-content-between align-items-center"
                onClick={() => handleSelect(patient)}
              >
                <div>
                  <strong>{formatPatientName(patient)}</strong>
                  {patient.birthDate && (
                    <span className="text-muted ms-2">
                      DOB: {patient.birthDate}
                    </span>
                  )}
                </div>
                <div className="text-end">
                  {patient.gender && (
                    <span className="badge bg-secondary me-2">
                      {patient.gender}
                    </span>
                  )}
                  {mrn && (
                    <span className="badge bg-info text-dark">
                      MRN: {mrn}
                    </span>
                  )}
                </div>
              </button>
            );
          })}
        </div>
      )}
    </div>
  );
}
