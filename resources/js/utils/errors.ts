/** The message for a field, also when it is about one entry of it: `keywords` finds `keywords.2`. */
export function errorFor(errors: Partial<Record<string, string>>, field: string): string | undefined {
    return errors[field] ?? Object.entries(errors).find(([key]) => key.startsWith(`${field}.`))?.[1];
}
