import { apiRequest } from './client';
import type {
  DraftInput,
  EmployeeRequestDetail,
  EmployeeRequestSummary,
  Paginated,
  RequestStatus,
  User,
} from './types';

type Envelope<T> = { data: T };

const unwrap = <T>(promise: Promise<Envelope<T>>): Promise<T> => promise.then((body) => body.data);

export const api = {
  login: (email: string, password: string) =>
    unwrap(apiRequest<Envelope<User>>('/api/login', { method: 'POST', body: { email, password } })),

  logout: () => apiRequest<void>('/api/logout', { method: 'POST' }),

  me: () => unwrap(apiRequest<Envelope<User>>('/api/me')),

  currencies: () => unwrap(apiRequest<Envelope<string[]>>('/api/currencies')),

  listRequests: (query: { status?: RequestStatus; page?: number } = {}) => {
    const params = new URLSearchParams();
    if (query.status) params.set('status', query.status);
    if (query.page && query.page > 1) params.set('page', String(query.page));
    const search = params.toString();

    return apiRequest<Paginated<EmployeeRequestSummary>>(`/api/requests${search ? `?${search}` : ''}`);
  },

  getRequest: (id: number) => unwrap(apiRequest<Envelope<EmployeeRequestDetail>>(`/api/requests/${id}`)),

  createDraft: (input: DraftInput) =>
    unwrap(apiRequest<Envelope<EmployeeRequestDetail>>('/api/requests', { method: 'POST', body: input })),

  replaceDraft: (id: number, input: DraftInput) =>
    unwrap(apiRequest<Envelope<EmployeeRequestDetail>>(`/api/requests/${id}`, { method: 'PUT', body: input })),

  submit: (id: number) =>
    unwrap(apiRequest<Envelope<EmployeeRequestDetail>>(`/api/requests/${id}/submit`, { method: 'POST' })),
};
