export function splitCodes(input: string): string[] { return [...new Set(input.toUpperCase().split(/[\s,]+/).filter(Boolean))] }
