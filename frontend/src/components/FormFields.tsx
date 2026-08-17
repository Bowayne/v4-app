import { InputHTMLAttributes, SelectHTMLAttributes, TextareaHTMLAttributes, FocusEvent } from 'react';
import { toTitleCase } from '../lib/format';

interface FormFieldProps {
  label: string;
  error?: string;
  // Auto-corrects to Title Case on blur (which also covers "press Save", since clicking a
  // Save button blurs the currently-focused field first) -- regardless of how the user typed
  // it. Opt-in per field: never set on serial number or checklist-item fields (kept uppercase),
  // or on email, phone, price, username, password, PIN, or reference-number fields, which must
  // stay exactly as typed.
  titleCase?: boolean;
}

export function TextField({
  label,
  error,
  titleCase,
  onBlur,
  ...props
}: FormFieldProps & InputHTMLAttributes<HTMLInputElement>) {
  const handleBlur = (e: FocusEvent<HTMLInputElement>) => {
    if (titleCase && props.onChange) {
      const corrected = toTitleCase(e.target.value);
      if (corrected !== e.target.value) {
        props.onChange({ ...e, target: { ...e.target, value: corrected } } as any);
      }
    }
    onBlur?.(e);
  };

  return (
    <div className="mb-4">
      <label className="block text-sm font-medium text-gray-700 mb-1">
        {label}
      </label>
      <input
        {...props}
        onBlur={handleBlur}
        // Chrome silently increments/decrements type="number" inputs by `step` on mouse-wheel
        // scroll while focused/hovered -- a common source of "I typed 250 but it shows 249.98"
        // bugs when the user scrolls the page with their cursor over the field. Blur on wheel
        // to opt out of that behavior; page scroll still works normally once unfocused.
        onWheel={props.type === 'number' ? (e) => e.currentTarget.blur() : undefined}
        className={`w-full px-3 py-2 border rounded-md text-sm focus:outline-none focus:ring-1 ${
          error
            ? 'border-red-300 focus:ring-red-500'
            : 'border-gray-300 focus:ring-primary'
        }`}
      />
      {error && <p className="text-sm text-red-600 mt-1">{error}</p>}
    </div>
  );
}

export function SelectField({
  label,
  error,
  children,
  ...props
}: FormFieldProps & SelectHTMLAttributes<HTMLSelectElement>) {
  return (
    <div className="mb-4">
      <label className="block text-sm font-medium text-gray-700 mb-1">
        {label}
      </label>
      <select
        {...props}
        className={`w-full px-3 py-2 border rounded-md text-sm focus:outline-none focus:ring-1 ${
          error
            ? 'border-red-300 focus:ring-red-500'
            : 'border-gray-300 focus:ring-primary'
        }`}
      >
        {children}
      </select>
      {error && <p className="text-sm text-red-600 mt-1">{error}</p>}
    </div>
  );
}

export function TextareaField({
  label,
  error,
  titleCase,
  onBlur,
  ...props
}: FormFieldProps & TextareaHTMLAttributes<HTMLTextAreaElement>) {
  const handleBlur = (e: FocusEvent<HTMLTextAreaElement>) => {
    if (titleCase && props.onChange) {
      const corrected = toTitleCase(e.target.value);
      if (corrected !== e.target.value) {
        props.onChange({ ...e, target: { ...e.target, value: corrected } } as any);
      }
    }
    onBlur?.(e);
  };

  return (
    <div className="mb-4">
      <label className="block text-sm font-medium text-gray-700 mb-1">
        {label}
      </label>
      <textarea
        {...props}
        onBlur={handleBlur}
        className={`w-full px-3 py-2 border rounded-md text-sm focus:outline-none focus:ring-1 ${
          error
            ? 'border-red-300 focus:ring-red-500'
            : 'border-gray-300 focus:ring-primary'
        }`}
      />
      {error && <p className="text-sm text-red-600 mt-1">{error}</p>}
    </div>
  );
}

export function Button({
  variant = 'primary',
  className = '',
  ...props
}: React.ButtonHTMLAttributes<HTMLButtonElement> & {
  variant?: 'primary' | 'secondary' | 'danger';
}) {
  const variantClasses = {
    primary: 'bg-primary text-white hover:bg-blue-700',
    secondary: 'bg-gray-200 text-gray-800 hover:bg-gray-300',
    danger: 'bg-danger text-white hover:bg-red-700',
  };

  return (
    <button
      {...props}
      className={`px-4 py-2 rounded-md font-medium text-sm transition ${variantClasses[variant]} ${className}`}
    />
  );
}

export function Modal({
  isOpen,
  onClose,
  title,
  children,
}: {
  isOpen: boolean;
  onClose: () => void;
  title: string;
  children: React.ReactNode;
}) {
  if (!isOpen) return null;

  return (
    <div className="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50">
      <div className="bg-white rounded-lg shadow-lg w-full max-w-md p-6">
        <div className="flex items-center justify-between mb-4">
          <h2 className="text-lg font-bold">{title}</h2>
          <button
            onClick={onClose}
            className="text-gray-500 hover:text-gray-700 text-2xl leading-none"
          >
            ×
          </button>
        </div>
        <div>{children}</div>
      </div>
    </div>
  );
}
