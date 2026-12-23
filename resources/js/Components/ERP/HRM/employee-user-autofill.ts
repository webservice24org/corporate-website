// Only these user profile fields may be copied into an employee form.
export const profileKeys = [
    "employee_number", "first_name", "middle_name", "last_name", "work_email", "personal_phone",
    "date_of_birth", "gender", "present_address", "city", "country",
] as const;

export type ProfileKey = typeof profileKeys[number];
export type ProfileFields = Partial<Record<ProfileKey, string>>;
export type LinkedForm = Record<ProfileKey, string> & { user_id: string };
export type ImportedFields = Partial<Record<ProfileKey, { value: string; previous: string }>>;

export type EmployeeProfileResponse = {
    user_id: number;
    fields: ProfileFields;
    has_profile: boolean;
    profile_photo: string | null;
    needs_last_name: boolean;
};

export function parseProfileResponse(payload: unknown, selectedId: string): EmployeeProfileResponse {
    if (!payload || typeof payload !== "object") throw new Error("Invalid profile response.");
    const response = payload as Partial<EmployeeProfileResponse>;
    if (String(response.user_id) !== selectedId || !response.fields || typeof response.fields !== "object" ||
        Array.isArray(response.fields)) {
        throw new Error("The returned profile does not match the selected account.");
    }
    const fields: ProfileFields = {};
    for (const key of profileKeys) {
        const value = response.fields[key];
        if (typeof value === "string" && value.trim() !== "") fields[key] = value;
    }
    return {
        user_id: Number(response.user_id),
        fields,
        has_profile: response.has_profile === true,
        profile_photo: typeof response.profile_photo === 'string' ? response.profile_photo : null,
        needs_last_name: response.needs_last_name === true,
    };
}

/** Merge only the allowlisted fields; preserve manual/saved values unless HR
 * explicitly requests replacement. The prior values are tracked for safe account switching. */
export function applyProfile<T extends LinkedForm>(
    current: T,
    profile: ProfileFields,
    oldImports: ImportedFields,
    replace = false,
): { data: T; imported: ImportedFields } {
    const updates: ProfileFields = {};
    const imported: ImportedFields = { ...oldImports };
    for (const key of profileKeys) {
        const next = profile[key];
        if (!next || ((!replace || key === "employee_number") && (current[key] ?? "").trim() !== "")) continue;
        if (current[key] === next) continue;
        const earlier = oldImports[key];
        const previous = earlier && current[key] === earlier.value ? earlier.previous : current[key];
        updates[key] = next;
        imported[key] = { value: next, previous };
    }
    return { data: { ...current, ...updates }, imported };
}

/** Restore only unchanged values imported in this form session. Never silently
 * remove saved employee data or a field the administrator edited manually. */
export function changeLinkedUser<T extends LinkedForm>(current: T, selectedId: string, imported: ImportedFields): T {
    const updates: ProfileFields = {};
    for (const key of profileKeys) {
        const change = imported[key];
        if (change && current[key] === change.value) updates[key] = change.previous;
    }
    return { ...current, ...updates, user_id: selectedId };
}
