import { useEffect, useMemo, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Layout } from '../components/Layout';
import { Button, TextField, TextareaField, SelectField } from '../components/FormFields';
import { ImportantToggle } from '../components/ImportantToggle';
import { useAuth } from '../contexts/AuthContext';
import { useQuery } from '../hooks/useQuery';
import { usePreservedListState } from '../hooks/usePreservedListState';
import { resourceScope } from '../lib/permissions';
import { apiClient } from '../lib/api';
import { formatDate, formatElapsed, isStaleStatus, STALE_STATUS_DAYS, toTitleCase, taskJobStatusBadge, jobStatusLabel, statusLabelMatches } from '../lib/format';

const PRIORITY_OPTIONS = [
  { value: 'low', label: 'Low' },
  { value: 'normal', label: 'Normal' },
  { value: 'high', label: 'High' },
];

// Bumped (was 'tasks_sort_mode') to force a fresh default onto browsers that had 'manual'
// saved from before -- see sortMode init below, oldest-first is now the default for everyone.
const SORT_KEY = 'tasks_sort_mode_v2';
const SORT_OPTIONS = [
  { value: 'manual', label: 'Manual (drag to reorder)' },
  { value: 'customer_az', label: 'Customer: A to Z' },
  { value: 'customer_za', label: 'Customer: Z to A' },
  { value: 'newest', label: 'Newest First' },
  { value: 'oldest', label: 'Oldest First' },
];

const priorityColor: Record<string, string> = {
  low: 'bg-gray-100 text-gray-600',
  normal: 'bg-blue-100 text-blue-700',
  high: 'bg-red-100 text-red-700',
};

const isOverdue = (dueDate: string | null, status: string) =>
  !!dueDate && status !== 'completed' && dueDate < new Date().toISOString().split('T')[0];

export function TasksListPage() {
  const { user, permissions } = useAuth();
  const canManageAll = resourceScope(permissions, 'tasks', 'edit') === 'all';

  // Admins (canManageAll) always see every staff member's tasks -- no mine/all toggle for
  // them, they're responsible for the whole queue, not just their own items.
  const { search, setSearch } = usePreservedListState();
  const [showCompleted, setShowCompleted] = useState(false);
  const [newTitle, setNewTitle] = useState('');
  const [adding, setAdding] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [error, setError] = useState('');
  // Oldest-first is the default for everyone, admins included -- the whole staff queue
  // auto-arranges by age rather than requiring a manual drag-order pass. Either role can still
  // switch modes (including back to manual) via the dropdown; that explicit choice is
  // remembered per-browser via localStorage and overrides this default on return visits.
  const [sortMode, setSortMode] = useState(() => localStorage.getItem(SORT_KEY) || 'oldest');

  const changeSort = (mode: string) => {
    setSortMode(mode);
    localStorage.setItem(SORT_KEY, mode);
  };

  // Always fetch the server's full allowed set (for an 'own' scope user that's already just
  // their assigned/created/shared tasks; for an 'all' scope user, "My Tasks" vs "All Staff" is
  // then just a client-side filter over the same fetch, rather than two different queries).
  // Sort is applied server-side (see TasksController::list()) so "Manual" reflects sort_order
  // and the others (customer, date) don't need re-deriving client-side.
  // Polled (matches TaskSidebar's cadence) so another staff member's change -- e.g. a manager
  // flagging a job important -- shows up here without a manual page reload.
  const { data: tasks, isLoading, error: loadError, refetch } = useQuery<any[]>(
    () => apiClient.getTasks({ show_all: '1', sort: sortMode }),
    [sortMode],
    { refetchInterval: 60000 }
  );

  const { data: staff } = useQuery<any[]>(() => apiClient.getUsers(), [], { skip: !canManageAll });

  const isMineTask = (t: any) =>
    String(t.assigned_to) === String(user?.id) || String(t.created_by) === String(user?.id) || t.visibility === 'all_staff';

  const visibleTasks = useMemo(() => {
    if (!tasks) return [];
    const scoped = canManageAll ? tasks : tasks.filter(isMineTask);
    let result = scoped.filter((t: any) => showCompleted || t.status !== 'completed');
    if (search) {
      const term = search.toLowerCase();
      result = result.filter(
        (t: any) =>
          t.title?.toLowerCase().includes(term) ||
          t.description?.toLowerCase().includes(term) ||
          t.customer_name?.toLowerCase().includes(term) ||
          t.job_number?.toLowerCase().includes(term) ||
          t.job_fault?.toLowerCase().includes(term) ||
          t.job_repairs?.toLowerCase().includes(term) ||
          (t.job_status && statusLabelMatches(jobStatusLabel(t.job_status), search))
      );
    }
    return result;
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tasks, showCompleted, canManageAll, user?.id, search]);

  const completedCount = useMemo(() => {
    const scoped = canManageAll ? (tasks || []) : (tasks || []).filter(isMineTask);
    return scoped.filter((t: any) => t.status === 'completed').length;
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tasks, canManageAll, user?.id]);

  // Local copy so a drag can reorder immediately, without waiting on a round-trip -- kept in
  // sync with the server list whenever it changes (new sort mode, refetch, etc), except mid-drag
  // -- the 60s background poll above could otherwise land between dragstart and drop and yank
  // cards out from under the user's cursor.
  const [orderedTasks, setOrderedTasks] = useState<any[]>([]);
  const [dragId, setDragId] = useState<number | null>(null);
  useEffect(() => {
    if (dragId === null) setOrderedTasks(visibleTasks);
  }, [visibleTasks, dragId]);

  const handleDragOver = (overId: number) => {
    if (dragId === null || dragId === overId) return;
    setOrderedTasks((prev) => {
      const from = prev.findIndex((t) => t.id === dragId);
      const to = prev.findIndex((t) => t.id === overId);
      if (from === -1 || to === -1) return prev;
      const next = [...prev];
      const [moved] = next.splice(from, 1);
      next.splice(to, 0, moved);
      return next;
    });
  };

  const handleDrop = async () => {
    if (dragId === null) return;
    setDragId(null);
    // Best-effort -- a task the current user can see but can't edit (someone else's shared
    // all_staff item) 403s and is simply left at its old sort_order; the next refetch snaps
    // the list back to whatever actually persisted.
    await Promise.allSettled(orderedTasks.map((t, idx) => apiClient.updateTask(t.id, { sort_order: idx * 10 })));
    refetch();
  };

  const toggleImportant = async (task: any) => {
    try {
      await apiClient.updateTask(task.id, { is_important: !task.is_important });
      refetch();
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to update task');
    }
  };

  // Same "Mark As Busy" toggle as TaskSidebar -- available here too so an admin working from
  // the full Tasks page (not just the sidebar) can flag themselves as busy on something.
  const toggleBusy = async (task: any) => {
    try {
      await apiClient.updateTask(task.id, { status: task.status === 'in_progress' ? 'pending' : 'in_progress' });
      refetch();
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to update task');
    }
  };

  const handleQuickAdd = async () => {
    const title = newTitle.trim();
    if (!title) return;
    setAdding(true);
    setError('');
    try {
      await apiClient.createTask({ title: toTitleCase(title) });
      setNewTitle('');
      refetch();
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to add task');
    } finally {
      setAdding(false);
    }
  };

  const toggleComplete = async (task: any) => {
    try {
      await apiClient.updateTask(task.id, { status: task.status === 'completed' ? 'pending' : 'completed' });
      refetch();
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to update task');
    }
  };

  const handleDelete = async (task: any) => {
    if (!window.confirm(`Delete task "${task.title}"?`)) return;
    try {
      await apiClient.deleteTask(task.id);
      refetch();
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to delete task');
    }
  };

  return (
    <Layout>
      <div className="max-w-3xl mx-auto space-y-6">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h1 className="text-2xl sm:text-3xl font-bold">Tasks</h1>
          {canManageAll && (
            <span className="text-sm px-3 py-1.5 rounded-md font-medium bg-gray-100 text-gray-600">All Staff</span>
          )}
        </div>

        {error && <div className="p-3 bg-red-100 border border-red-400 text-red-700 rounded text-sm">{error}</div>}

        <div className="bg-white p-4 rounded-lg shadow">
          <input
            type="text"
            placeholder="Search by title, notes, customer, job #, fault, repair, or status..."
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            className="w-full px-4 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary"
          />
        </div>

        <div className="bg-white p-3 rounded-lg shadow flex flex-wrap items-center gap-2">
          <label className="text-sm text-gray-500 flex-none">Sort:</label>
          <select
            value={sortMode}
            onChange={(e) => changeSort(e.target.value)}
            className="text-sm px-2 py-1.5 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary"
          >
            {SORT_OPTIONS.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
          </select>
          {sortMode === 'manual' && (
            <span className="text-xs text-gray-400">Drag a task to reorder it</span>
          )}
        </div>

        <div className="bg-white p-3 rounded-lg shadow flex gap-2">
          <input
            type="text"
            value={newTitle}
            onChange={(e) => setNewTitle(e.target.value)}
            onKeyDown={(e) => { if (e.key === 'Enter') handleQuickAdd(); }}
            placeholder="+ Add a task"
            disabled={adding}
            className="flex-1 px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary"
          />
          <Button type="button" variant="primary" onClick={handleQuickAdd} disabled={adding || !newTitle.trim()}>
            Add
          </Button>
        </div>

        {isLoading ? (
          <div className="text-center py-12 text-gray-600">Loading tasks...</div>
        ) : loadError ? (
          <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded">{loadError}</div>
        ) : orderedTasks.length === 0 ? (
          <div className="text-center py-12 text-gray-600">
            {search ? 'No matching tasks' : 'Nothing here — add a task above.'}
          </div>
        ) : (
          <div className="bg-white rounded-lg shadow divide-y">
            {orderedTasks.map((task: any) => (
              <TaskRow
                key={task.id}
                task={task}
                currentUserId={user?.id}
                canManageAll={canManageAll}
                staff={staff || []}
                isEditing={editingId === task.id}
                draggable={sortMode === 'manual'}
                onDragStart={() => setDragId(task.id)}
                onDragOver={() => handleDragOver(task.id)}
                onDrop={handleDrop}
                onToggleEdit={() => setEditingId(editingId === task.id ? null : task.id)}
                onToggleComplete={() => toggleComplete(task)}
                onToggleImportant={() => toggleImportant(task)}
                onToggleBusy={() => toggleBusy(task)}
                onDelete={() => handleDelete(task)}
                onSaved={() => { setEditingId(null); refetch(); }}
                onError={setError}
              />
            ))}
          </div>
        )}

        {!showCompleted && completedCount > 0 && (
          <button onClick={() => setShowCompleted(true)} className="text-sm text-gray-500 hover:text-gray-700">
            Show {completedCount} completed task{completedCount === 1 ? '' : 's'}
          </button>
        )}
        {showCompleted && (
          <button onClick={() => setShowCompleted(false)} className="text-sm text-gray-500 hover:text-gray-700">
            Hide completed
          </button>
        )}
      </div>
    </Layout>
  );
}

function TaskRow({
  task, currentUserId, canManageAll, staff, isEditing, draggable, onDragStart, onDragOver, onDrop,
  onToggleEdit, onToggleComplete, onToggleImportant, onToggleBusy, onDelete, onSaved, onError,
}: {
  task: any;
  currentUserId: number | undefined;
  canManageAll: boolean;
  staff: any[];
  isEditing: boolean;
  draggable: boolean;
  onDragStart: () => void;
  onDragOver: () => void;
  onDrop: () => void;
  onToggleEdit: () => void;
  onToggleComplete: () => void;
  onToggleImportant: () => void;
  onToggleBusy: () => void;
  onDelete: () => void;
  onSaved: () => void;
  onError: (msg: string) => void;
}) {
  const navigate = useNavigate();
  const [title, setTitle] = useState(task.title);
  const [description, setDescription] = useState(task.description || '');
  const [dueDate, setDueDate] = useState(task.due_date || '');
  const [priority, setPriority] = useState(task.priority || 'normal');
  const [assignedTo, setAssignedTo] = useState(String(task.assigned_to || ''));
  const [visibility, setVisibility] = useState(task.visibility || 'private');
  const [saving, setSaving] = useState(false);

  const handleSave = async () => {
    setSaving(true);
    try {
      const payload: any = {
        title: toTitleCase(title),
        description: toTitleCase(description),
        due_date: dueDate || null,
        priority,
      };
      if (canManageAll) {
        payload.assigned_to = assignedTo || currentUserId;
        payload.visibility = visibility;
      }
      await apiClient.updateTask(task.id, payload);
      onSaved();
    } catch (err: any) {
      onError(err?.response?.data?.message || 'Failed to save task');
    } finally {
      setSaving(false);
    }
  };

  return (
    <div
      className={`p-3 ${draggable ? 'cursor-grab active:cursor-grabbing' : ''}`}
      draggable={draggable}
      onDragStart={draggable ? onDragStart : undefined}
      onDragOver={draggable ? (e) => { e.preventDefault(); onDragOver(); } : undefined}
      onDrop={draggable ? (e) => { e.preventDefault(); onDrop(); } : undefined}
    >
      <div className="flex items-start gap-3">
        {draggable && (
          <span className="mt-1.5 flex-none text-gray-300 select-none" title="Drag to reorder">
            <svg viewBox="0 0 24 24" fill="currentColor" className="w-4 h-4">
              <circle cx="9" cy="6" r="1.5" /><circle cx="15" cy="6" r="1.5" />
              <circle cx="9" cy="12" r="1.5" /><circle cx="15" cy="12" r="1.5" />
              <circle cx="9" cy="18" r="1.5" /><circle cx="15" cy="18" r="1.5" />
            </svg>
          </span>
        )}
        <input
          type="checkbox"
          checked={task.status === 'completed'}
          onChange={onToggleComplete}
          className="mt-1 flex-none"
        />
        <ImportantToggle active={!!task.is_important} canToggle={canManageAll} onToggle={onToggleImportant} />
        <div
          className={`flex-1 min-w-0 ${task.job_id ? 'cursor-pointer' : ''}`}
          onClick={task.job_id ? () => navigate(`/jobs/${task.job_id}`) : undefined}
          title={task.job_id ? 'Open this job' : undefined}
        >
          {task.job_id && task.job_status && (
            <span className={`inline-block text-[11px] px-2 py-0.5 rounded-full font-semibold mb-1 mr-1 ${taskJobStatusBadge(task.job_status).className}`}>
              {taskJobStatusBadge(task.job_status).label}
            </span>
          )}
          {task.customer_name && (
            <span className="inline-block text-[11px] px-2 py-0.5 rounded-full font-semibold mb-1 bg-gray-100 text-gray-600">
              {task.customer_name}
            </span>
          )}
          <p className={`font-medium break-words ${task.status === 'completed' ? 'line-through text-gray-400' : ''} ${task.job_id ? 'hover:text-primary hover:underline' : ''}`}>
            {task.title}
          </p>
          {task.job_fault && (
            <p className="text-xs text-gray-600 mt-1 break-words"><span className="font-semibold">Fault:</span> {task.job_fault}</p>
          )}
          {task.job_repairs && (
            <p className="text-xs text-gray-600 mt-0.5 break-words"><span className="font-semibold">Repair:</span> {task.job_repairs}</p>
          )}
          <div className="flex flex-wrap items-center gap-2 mt-1">
            {task.due_date && (
              <span className={`text-[11px] px-2 py-0.5 rounded-full font-medium ${isOverdue(task.due_date, task.status) ? 'bg-red-100 text-red-700' : 'bg-gray-100 text-gray-600'}`}>
                Due {formatDate(task.due_date)}
              </span>
            )}
            {task.priority === 'high' && (
              <span className={`text-[11px] px-2 py-0.5 rounded-full font-medium ${priorityColor.high}`}>High Priority</span>
            )}
            {task.visibility === 'all_staff' && (
              <span className="text-[11px] px-2 py-0.5 rounded-full font-medium bg-teal-100 text-teal-700">Shared</span>
            )}
            <button
              type="button"
              onClick={(e) => { e.stopPropagation(); onToggleBusy(); }}
              className={`inline-flex items-center gap-1 text-[11px] px-2 py-0.5 rounded-full font-medium ${
                task.status === 'in_progress' ? 'bg-blue-100 text-blue-700 hover:bg-blue-200' : 'bg-gray-100 text-gray-500 hover:bg-gray-200'
              }`}
            >
              {task.status === 'in_progress' && <span className="w-1.5 h-1.5 rounded-full bg-blue-600 animate-pulse" />}
              {task.status === 'in_progress'
                ? canManageAll && task.busy_by_name ? `Busy: ${task.busy_by_name}` : 'Working On This'
                : 'Mark As Busy'}
            </button>
            {task.status_changed_at && task.status !== 'completed' && (
              <span
                className={`text-[11px] font-medium ${isStaleStatus(task.status_changed_at) ? 'text-red-600' : 'text-gray-400'}`}
                title={`${task.status === 'in_progress' ? 'In progress' : 'Pending'} for ${formatElapsed(task.status_changed_at)}${isStaleStatus(task.status_changed_at) ? ` -- ${STALE_STATUS_DAYS}+ days, may need attention` : ''}`}
              >
                {isStaleStatus(task.status_changed_at) && '🚨 '}
                {formatElapsed(task.status_changed_at)}
              </span>
            )}
          </div>
          {task.description && !isEditing && (
            <p className="text-sm text-gray-600 mt-1 break-words">{task.description}</p>
          )}
        </div>
        <div className="flex-none flex gap-1">
          <button onClick={onToggleEdit} className="text-xs px-2 py-1 bg-gray-100 text-gray-700 rounded hover:bg-gray-200">
            {isEditing ? 'Close' : 'Edit'}
          </button>
          <button onClick={onDelete} className="text-xs px-2 py-1 bg-red-100 text-red-700 rounded hover:bg-red-200">
            Delete
          </button>
        </div>
      </div>

      {isEditing && (
        <div className="mt-3 ml-7 p-3 bg-gray-50 rounded-md">
          <TextField label="Title" value={title} onChange={(e) => setTitle(e.target.value)} disabled={saving} />
          <TextareaField label="Notes" value={description} onChange={(e) => setDescription(e.target.value)} rows={2} disabled={saving} />
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <TextField label="Due Date" type="date" value={dueDate} onChange={(e) => setDueDate(e.target.value)} disabled={saving} />
            <SelectField label="Priority" value={priority} onChange={(e) => setPriority(e.target.value)} disabled={saving}>
              {PRIORITY_OPTIONS.map((p) => <option key={p.value} value={p.value}>{p.label}</option>)}
            </SelectField>
          </div>
          {canManageAll && (
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <SelectField label="Assigned To" value={assignedTo} onChange={(e) => setAssignedTo(e.target.value)} disabled={saving}>
                <option value={currentUserId}>Me</option>
                {staff.filter((s) => s.id !== currentUserId).map((s: any) => (
                  <option key={s.id} value={s.id}>{s.full_name || s.username}</option>
                ))}
              </SelectField>
              <SelectField label="Visible To" value={visibility} onChange={(e) => setVisibility(e.target.value)} disabled={saving}>
                <option value="private">Just the assignee</option>
                <option value="all_staff">All staff</option>
              </SelectField>
            </div>
          )}
          <Button type="button" variant="primary" onClick={handleSave} disabled={saving || !title.trim()}>
            {saving ? 'Saving...' : 'Save Changes'}
          </Button>
        </div>
      )}
    </div>
  );
}
