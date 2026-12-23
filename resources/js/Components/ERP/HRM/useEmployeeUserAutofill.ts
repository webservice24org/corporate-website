import { useEffect, useRef, useState } from "react";
import type { EmployeeFormData } from "./EmployeeForm";
import {
    applyProfile, changeLinkedUser, parseProfileResponse,
    type EmployeeProfileResponse, type ImportedFields,
} from "./employee-user-autofill";

type ProfileStatus = { kind: "idle" | "loading" | "success" | "error"; message: string };

export function useEmployeeUserAutofill(
    data: EmployeeFormData,
    setData: (update: (current: EmployeeFormData) => EmployeeFormData) => void,
    employeeId?: number,
) {
    const request = useRef<AbortController | null>(null);
    const imported = useRef<ImportedFields>({});
    const generation = useRef(0);
    const [profile, setProfile] = useState<EmployeeProfileResponse | null>(null);
    const [status, setStatus] = useState<ProfileStatus>({ kind: "idle", message: "" });

    useEffect(() => () => request.current?.abort(), []);

    async function loadProfile(userId: string) {
        request.current?.abort();
        const controller = new AbortController();
        const version = ++generation.current;
        request.current = controller;
        setProfile(null);
        setStatus({ kind: "loading", message: "Loading the selected user's profile…" });

        const encodedId = encodeURIComponent(userId);
        const url = employeeId === undefined
            ? `/erp/employees/login-users/${encodedId}/profile`
            : `/erp/employees/${employeeId}/login-users/${encodedId}/profile`;

        try {
            const res = await fetch(url, {
                method: "GET",
                headers: { Accept: "application/json" },
                credentials: "same-origin",
                cache: "no-store",
                signal: controller.signal,
            });

            if (!res.ok) {
                if (res.status === 409) throw new Error("This user is already linked to another employee. Select a different account.");
                if (res.status === 403 || res.status === 401) throw new Error("You are not authorized to load this profile.");
                if (res.status === 429) throw new Error("Too many profile requests. Wait a moment and try again.");
                throw new Error("Unable to load the profile. Retry or enter the employee details manually.");
            }

            const result = parseProfileResponse(await res.json(), userId);
            if (controller.signal.aborted || request.current !== controller) return;

            const previousImports = imported.current;

            // Inertia's functional setter reads the current form values, so typing
            // during a pending request is preserved and a stale response cannot
            // fill a different selected account.
            setData((current) => {
                if (generation.current !== version || current.user_id !== userId) return current;
                const merged = applyProfile(current, result.fields, previousImports);
                imported.current = merged.imported;
                return merged.data;
            });
            setProfile(result);
            const surnameHint = result.needs_last_name ? " Enter the last name manually if it is still empty." : "";
            setStatus({
                kind: "success",
                message: (result.has_profile
                    ? "Available profile fields filled where empty. Review all details before saving."
                    : "This account has no saved profile. Available name and email filled where empty.") + surnameHint,
            });
        } catch (error) {
            if (controller.signal.aborted || request.current !== controller) return;
            setStatus({ kind: "error", message: error instanceof Error ? error.message : "Could not load the profile." });
        } finally {
            if (request.current === controller) request.current = null;
        }
    }

    function selectUser(userId: string) {
        if (userId === data.user_id) return;
        request.current?.abort();
        request.current = null;
        generation.current++;
        const previous = imported.current;
        imported.current = {};
        setProfile(null);
        setData((current) => ({ ...changeLinkedUser(current, userId, previous), photo: userId ? null : current.photo, self_attendance_enabled: userId ? current.self_attendance_enabled : false }));
        if (userId) {
            void loadProfile(userId);
        } else {
            setStatus({ kind: "idle", message: "Account unlinked in this form. Saved and manually entered details retained; unchanged imported values restored." });
        }
    }

    function refreshProfile() {
        if (data.user_id && status.kind !== "loading") void loadProfile(data.user_id);
    }

    function replaceWithProfile() {
        if (!profile || String(profile.user_id) !== data.user_id || status.kind === "loading") return;
        if (!window.confirm("Replace the available name, email and personal profile fields with the selected user's saved values? Review before saving.")) return;
        const previousImports = imported.current;
        setData((current) => {
            if (current.user_id !== String(profile.user_id)) return current;
            const merged = applyProfile(current, profile.fields, previousImports, true);
            imported.current = merged.imported;
            return merged.data;
        });
        setStatus({ kind: "success", message: "Selected profile values applied. Review changes before saving. Missing values and HR-controlled fields were retained." });
    }

    return {
        selectUser, refreshProfile, replaceWithProfile, status,
        profilePhoto: profile && String(profile.user_id) === data.user_id ? profile.profile_photo : null,
        profileLoaded: !!profile && String(profile.user_id) === data.user_id,
        loading: status.kind === "loading",
        canReplace: !!profile && String(profile.user_id) === data.user_id && Object.keys(profile.fields).length > 0,
    };
}
