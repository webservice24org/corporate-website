/**
 * A missing relation can occur with imported or inconsistent legacy records.
 * Keep the employee visible, and make the missing reference explicit.
 */
export function employeeCompanyLabel(employee: {
    company?: { name: string } | null;
    company_id?: number | null;
}): string {
    return employee.company?.name ??
        (employee.company_id != null
            ? `Company unavailable (ID ${employee.company_id})`
            : "Company not assigned");
}
