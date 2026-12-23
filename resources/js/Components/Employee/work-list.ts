export type WorkStatus = "completed" | "pending";
export type WorkDraft = { key: number; description: string; status: WorkStatus | "" };
export type WorkItem = { position: number; description: string; status: WorkStatus };

export function workDraftError(items: WorkDraft[], maxItems: number, maxDescription: number): string | null {
    if (!items.length) return "Add at least one task before checkout.";
    if (items.length > maxItems) return `A maximum of ${maxItems} tasks is allowed.`;
    for (let i = 0; i < items.length; i++) {
        const {description, status} = items[i];
        if (!/[^\s\p{Z}\p{C}]/u.test(description)) return `Describe the work for task ${i + 1}.`;
        if ([...description.trim()].length > maxDescription) return `Task ${i + 1} exceeds ${maxDescription} characters.`;
        if (status !== "completed" && status !== "pending") return `Choose Completed or Pending for task ${i + 1}.`;
    }
    return null;
}

export function serializeWork(items: WorkDraft[], maxItems: number, maxDescription: number): {description: string; status: WorkStatus}[] {
    const error = workDraftError(items, maxItems, maxDescription);
    if (error) throw new Error(error);
    return items.map(({description, status}) => ({ description: description.trim(), status: status as WorkStatus }));
}

export function workCounts(items: {status: string}[]) {
    return {
        total: items.length,
        completed: items.filter(item => item.status === "completed").length,
        pending: items.filter(item => item.status === "pending").length,
    };
}
