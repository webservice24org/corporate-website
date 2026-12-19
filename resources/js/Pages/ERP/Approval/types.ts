export type Company = { id: number; name: string; code: string };
export type Context = { companies: Company[]; company: Company | null };
export type Choice = { id: number; name: string };
export type Definition = { id: number; code: string; name: string; enabled: boolean; revision: number };
export type Step = { name: string; user_ids: number[] };
export type Version = {
    id: number; version_number: number; state: string;
    effective_from: string; effective_until: string | null;
    conditions: { min_days?: string; max_days?: string; department_ids?: number[] };
    hash: string; steps: Step[];
};
export type Event = { revision?: number; sequence?: number; action: string; actor_id: number; reason: string | null; occurred_at: string };
export type Pagination = { previous: string | null; next: string | null; page: number } | null;
