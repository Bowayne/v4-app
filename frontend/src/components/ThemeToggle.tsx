import { useTheme, ThemePref } from '../contexts/ThemeContext';

const OPTIONS: { pref: ThemePref; title: string; icon: JSX.Element }[] = [
  {
    pref: 'light',
    title: 'Light',
    icon: (
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="w-4 h-4">
        <circle cx="12" cy="12" r="4" />
        <path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.41-1.41M17.66 6.34l1.41-1.41" />
      </svg>
    ),
  },
  {
    pref: 'dark',
    title: 'Dark',
    icon: (
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="w-4 h-4">
        <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z" />
      </svg>
    ),
  },
  {
    pref: 'system',
    title: 'System',
    icon: (
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="w-4 h-4">
        <rect x="2" y="4" width="20" height="13" rx="2" />
        <path d="M8 21h8M12 17v4" />
      </svg>
    ),
  },
];

// Three-icon light/dark/system control -- lives in the top nav of both the staff app
// (Layout.tsx) and the client portal (PortalLayout.tsx), same underlying ThemeContext.
export function ThemeToggle() {
  const { pref, setPref } = useTheme();

  return (
    <div className="flex items-center gap-0.5 p-0.5 bg-gray-100 dark:bg-gray-800 rounded-md">
      {OPTIONS.map((o) => (
        <button
          key={o.pref}
          type="button"
          title={o.title}
          aria-label={`${o.title} theme`}
          aria-pressed={pref === o.pref}
          onClick={() => setPref(o.pref)}
          className={`p-1.5 rounded transition ${
            pref === o.pref
              ? 'bg-white dark:bg-gray-600 text-primary shadow-sm'
              : 'text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-200'
          }`}
        >
          {o.icon}
        </button>
      ))}
    </div>
  );
}
