import { useState } from 'react';

// A boolean preference that survives reloads/logouts via localStorage -- once a user
// (staff or portal) turns "Show All" on, it stays on until they explicitly turn it off.
export function usePersistedToggle(key: string, defaultValue = false) {
  const storageKey = `showAll:${key}`;
  const [value, setValue] = useState<boolean>(() => {
    const stored = localStorage.getItem(storageKey);
    return stored === null ? defaultValue : stored === '1';
  });

  const setPersisted = (next: boolean) => {
    setValue(next);
    localStorage.setItem(storageKey, next ? '1' : '0');
  };

  return [value, setPersisted] as const;
}
