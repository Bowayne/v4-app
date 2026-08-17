// The "siren" flag button on job-linked tasks -- click to mark/unmark a task as urgent.
// Manager/admin-only ('all' scope on the tasks resource); technicians see it lit but can't
// click it (backend also rejects the write, this is just the UI reflecting that).
export function ImportantToggle({
  active,
  canToggle,
  onToggle,
  size = 'md',
}: {
  active: boolean;
  canToggle: boolean;
  onToggle: () => void;
  size?: 'sm' | 'md';
}) {
  const dim = size === 'sm' ? 'w-4 h-4' : 'w-5 h-5';
  const box = size === 'sm' ? 'p-1' : 'p-1.5';

  return (
    <button
      type="button"
      onClick={(e) => {
        e.stopPropagation();
        if (canToggle) onToggle();
      }}
      disabled={!canToggle}
      title={
        !canToggle
          ? active
            ? 'Marked important (only managers can change this)'
            : 'Only managers can mark tasks important'
          : active
            ? 'Marked important -- click to unmark'
            : 'Mark as important'
      }
      className={`relative flex-none rounded-full ${box} ${canToggle ? 'cursor-pointer hover:bg-gray-100' : 'cursor-default'}`}
    >
      {active && (
        <>
          <span className="absolute inset-0 rounded-full bg-red-400 opacity-75 animate-ping" />
          <span className="absolute inset-0 rounded-full bg-blue-400 opacity-40 animate-ping [animation-delay:0.5s]" />
        </>
      )}
      <svg
        viewBox="0 0 24 24"
        fill={active ? 'currentColor' : 'none'}
        stroke="currentColor"
        strokeWidth="2"
        className={`relative ${dim} ${active ? 'siren-flash' : 'text-gray-300'}`}
      >
        <path d="M7 18v-6a5 5 0 0 1 10 0v6" strokeLinecap="round" strokeLinejoin="round" />
        <rect x="5" y="18" width="14" height="3" rx="1" strokeLinecap="round" strokeLinejoin="round" />
        <path d="M12 3v2" strokeLinecap="round" />
      </svg>
    </button>
  );
}
