import { useState, useEffect } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import {
  fetchPatientsList,
  PATIENT_LIST_PAGE_SIZE,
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

  const searching = debouncedSearch.trim().length >= 2;

  const listQuery = useQuery({
    queryKey: ['patient-list', PATIENT_LIST_PAGE_SIZE],
    queryFn: () => fetchPatientsList({ count: PATIENT_LIST_PAGE_SIZE, offset: 0 }),
    enabled: !searching,
  });

  const searchQuery = useQuery({
    queryKey: ['patient-search', debouncedSearch.trim()],
    queryFn: () => searchPatients(debouncedSearch.trim()),
    enabled: searching,
  });

  const activeQuery = searching ? searchQuery : listQuery;

  const patients: FhirPatient[] =
    activeQuery.data?.entry?.map((e) => e.resource).filter((r) => r.resourceType === 'Patient') ?? [];

  function handleSelect(patient: FhirPatient) {
    navigate(`/patient/${patient.id}`);
  }

  const isLoading = activeQuery.isLoading;
  const isError = activeQuery.isError;
  const error = activeQuery.error;

  return (
    <div className="container-fluid mt-4 px-4" style={{ maxWidth: 960 }}>
      <h2 className="mb-2">Patients</h2>
      <p className="text-muted mb-3">
        {searching
          ? `Results for "${debouncedSearch.trim()}". Clear the box to see the directory list again.`
          : `Directory (up to ${PATIENT_LIST_PAGE_SIZE} patients, sorted by last name). Type at least two letters to search by name.`}
      </p>

      <input
        type="text"
        className="form-control form-control-lg mb-3"
        placeholder="Search patients by name..."
        value={search}
        onChange={(e) => setSearch(e.target.value)}
        autoFocus
      />

      {isLoading && (
        <div className="text-center py-4">
          <div className="spinner-border text-primary" role="status">
            <span className="visually-hidden">Loading...</span>
          </div>
        </div>
      )}

      {isError && (
        <div className="alert alert-danger" role="alert">
          {searching ? 'Search failed' : 'Could not load patient list'}:{' '}
          {error instanceof Error ? error.message : 'Unknown error'}
        </div>
      )}

      {!isLoading && !isError && patients.length === 0 && searching && (
        <p className="text-muted">No patients found.</p>
      )}

      {!isLoading && !isError && patients.length === 0 && !searching && (
        <p className="text-muted">No patients returned.</p>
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
                    <span className="text-muted ms-2">DOB: {patient.birthDate}</span>
                  )}
                </div>
                <div className="text-end">
                  {patient.gender && (
                    <span className="badge bg-secondary me-2">{patient.gender}</span>
                  )}
                  {mrn && <span className="badge bg-info text-dark">MRN: {mrn}</span>}
                </div>
              </button>
            );
          })}
        </div>
      )}
    </div>
  );
}
