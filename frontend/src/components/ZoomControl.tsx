import { useState, useEffect, useCallback } from "react";

const STORAGE_KEY = "v4-zoom-pref";
const STEPS = [70, 80, 90, 100, 110, 120, 130];
const DEFAULT_ZOOM = 100;

function readZoom(): number {
  const raw = localStorage.getItem(STORAGE_KEY);
  const parsed = raw ? parseInt(raw, 10) : NaN;
  return STEPS.includes(parsed) ? parsed : DEFAULT_ZOOM;
}

function applyZoom(pct: number) {
  // CSS zoom scales the entire page layout without affecting window.innerWidth,
  // giving a true "browser zoom" feel that persists across route changes.
  (document.documentElement.style as any).zoom = `${pct}%`;
}

export function ZoomControl() {
  const [zoom, setZoomState] = useState<number>(readZoom);

  // Apply on first mount
  useEffect(() => {
    applyZoom(zoom);
  }, []); // eslint-disable-line react-hooks/exhaustive-deps

  const setZoom = useCallback((next: number) => {
    localStorage.setItem(STORAGE_KEY, String(next));
    setZoomState(next);
    applyZoom(next);
  }, []);

  const decrease = () => {
    const idx = STEPS.indexOf(zoom);
    if (idx > 0) setZoom(STEPS[idx - 1]);
  };

  const increase = () => {
    const idx = STEPS.indexOf(zoom);
    if (idx < STEPS.length - 1) setZoom(STEPS[idx + 1]);
  };

  const atMin = zoom === STEPS[0];
  const atMax = zoom === STEPS[STEPS.length - 1];

  return (
    <div
      className="flex items-center gap-0 p-0.5 bg-gray-100 dark:bg-gray-800 rounded-md"
      title={`Page zoom: ${zoom}% — saved for this device`}
    >
      {/* Decrease */}
      <button
        type="button"
        aria-label="Zoom out"
        onClick={decrease}
        disabled={atMin}
        className={`p-1.5 rounded transition leading-none text-sm font-bold select-none
          ${atMin
            ? "text-gray-300 dark:text-gray-600 cursor-not-allowed"
            : "text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-200 hover:bg-white dark:hover:bg-gray-600"
          }`}
      >
        −
      </button>

      {/* Current value — clicking resets to 100% */}
      <button
        type="button"
        aria-label={`Current zoom ${zoom}% — click to reset to 100%`}
        onClick={() => setZoom(DEFAULT_ZOOM)}
        className={`px-1 py-1 rounded text-xs font-semibold tabular-nums transition min-w-[36px] text-center
          ${zoom === DEFAULT_ZOOM
            ? "text-gray-500 dark:text-gray-400"
            : "text-primary bg-white dark:bg-gray-600 shadow-sm"
          }`}
      >
        {zoom}%
      </button>

      {/* Increase */}
      <button
        type="button"
        aria-label="Zoom in"
        onClick={increase}
        disabled={atMax}
        className={`p-1.5 rounded transition leading-none text-sm font-bold select-none
          ${atMax
            ? "text-gray-300 dark:text-gray-600 cursor-not-allowed"
            : "text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-200 hover:bg-white dark:hover:bg-gray-600"
          }`}
      >
        +
      </button>
    </div>
  );
}
