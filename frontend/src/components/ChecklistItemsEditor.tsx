import { CHECKLIST_GROUPS } from '../lib/checklistGroups';

interface ChecklistItemsEditorProps {
  values: Record<string, string>;
  onChange: (values: Record<string, string>) => void;
  disabled?: boolean;
}

const ANSWER_OPTIONS = ['', 'Pass', 'Fail', 'N/A'];

const KNOWN_QUESTIONS = new Set(CHECKLIST_GROUPS.flatMap((g) => g.items));

export function ChecklistItemsEditor({ values, onChange, disabled }: ChecklistItemsEditorProps) {
  const setAnswer = (question: string, answer: string) => {
    if (answer === '') {
      const next = { ...values };
      delete next[question];
      onChange(next);
    } else {
      onChange({ ...values, [question]: answer });
    }
  };

  // Anything already in `values` that isn't one of the 41 canonical questions (older/other
  // scan tool versions, or a manually-added item) -- mirrors groupChecklistItems()'s "Other"
  // bucket on the read-only view, so nothing that's visible there goes uneditable here.
  const otherQuestions = Object.keys(values).filter((q) => !KNOWN_QUESTIONS.has(q));

  const renderRow = (question: string) => {
    const current = values[question] || '';
    // A stored value that isn't Pass/Fail/N/A (free text from an older tool version) would
    // otherwise silently reset to blank the moment this select renders -- keep it selectable
    // instead of clobbering it.
    const options = ANSWER_OPTIONS.includes(current) ? ANSWER_OPTIONS : [...ANSWER_OPTIONS, current];
    return (
      <div key={question} className="flex items-center justify-between gap-3 py-1 border-b text-sm">
        <span className="flex-1">{question}</span>
        <select
          value={current}
          onChange={(e) => setAnswer(question, e.target.value)}
          disabled={disabled}
          className="px-2 py-1 border border-gray-300 rounded-md text-sm w-28"
        >
          {options.map((opt) => (
            <option key={opt} value={opt}>{opt || '--'}</option>
          ))}
        </select>
      </div>
    );
  };

  return (
    <div>
      {CHECKLIST_GROUPS.map((group) => (
        <div key={group.title} className="mb-4 last:mb-0">
          <h3 className="text-sm font-bold uppercase mb-2" style={{ color: group.color }}>
            {group.title}
          </h3>
          <div className="space-y-1">
            {group.items.map(renderRow)}
          </div>
        </div>
      ))}
      {otherQuestions.length > 0 && (
        <div className="mb-4 last:mb-0">
          <h3 className="text-sm font-bold uppercase mb-2" style={{ color: '#6b7280' }}>
            Other
          </h3>
          <div className="space-y-1">
            {otherQuestions.map(renderRow)}
          </div>
        </div>
      )}
    </div>
  );
}
