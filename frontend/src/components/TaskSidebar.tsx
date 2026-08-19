import { useEffect, useMemo, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { useAuth } from '../contexts/AuthContext';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { hasTab, resourceScope } from '../lib/permissions';
import { formatDate, formatElapsed, isStaleStatus, STALE_STATUS_DAYS, toTitleCase, taskJobStatusBadge, jobStatusLabel, statusLabelMatches } from '../lib/format';
import { ImportantToggle } from './ImportantToggle';

const HIDDEN_KEY = 'task_sidebar_hidden';

const isOverdue = (dueDate: string | null, status: string) =>
  !!dueDate && status !== 'completed' && dueDate < new Date().toISOString().split('T')[0];

export function TaskSidebar({ topOffset }: { topOffset: number }) {
  const navigate = useNavigate();
  const { user, permissions } = useAuth();
  const canSee = hasTab(permissions, 'tasks');
  // Admins see every staff member's tasks here, not just their own -- same "always all,
  // no toggle" rule as the full Tasks page (user's call 2026-08-12).
  const canManageAll = resourceScope(permissions, 'tasks', 'edit') === 'all';

  const [hidden, setHidden] = useState(() => localStorage.getItem(HIDDEN_KEY) === '1');
  const [newTitle, setNewTitle] = useState('');
  const [adding, setAdding] = useState(false);
  const [search, setSearch] = useState('');

  // The sidebar always defaults back to visible after a logout/login cycle -- AuthContext.logout()
  // clears HIDDEN_KEY, so pick that up here rather than only reading it once at mount.
  useEffect(() => {
    const onStorage = () => setHidden(localStorage.getItem(HIDDEN_KEY) === '1');
    window.addEventListener('storage', onStorage);
    return () => window.removeEventListener('storage', onStorage);
  }, []);

  const { data: tasks, refetch } = useQuery<any[]>(
    () => apiClient.getTasks({ show_all: '1' }),
    [],
    { skip: !canSee, refetchInterval: 60000 }
  );

  const myTasks = useMemo(() => {
    if (!tasks) return [];
    const term = search.trim().toLowerCase();
    return tasks
      .filter((t: any) =>
        t.status !== 'completed' &&
        (canManageAll ||
          String(t.assigned_to) === String(user?.id) ||
          String(t.created_by) === String(user?.id) ||
          t.visibility === 'all_staff')
      )
      .filter((t: any) =>
        !term ||
        t.title?.toLowerCase().includes(term) ||
        t.description?.toLowerCase().includes(term) ||
        t.customer_name?.toLowerCase().includes(term) ||
        t.job_number?.toLowerCase().includes(term) ||
        t.job_fault?.toLowerCase().includes(term) ||
        t.job_repairs?.toLowerCase().includes(term) ||
        (t.job_status && statusLabelMatches(jobStatusLabel(t.job_status), search))
      )
      // Auto-arranged oldest to newest (by creation date) -- matches the Tasks page's default
      // sort, so the sidebar's ordering isn't a surprise once you open the full page.
      .sort((a: any, b: any) => (a.created_at || '').localeCompare(b.created_at || ''));
  }, [tasks, user?.id, canManageAll, search]);

  if (!canSee) return null;

  const toggleHidden = () => {
    const next = !hidden;
    setHidden(next);
    localStorage.setItem(HIDDEN_KEY, next ? '1' : '0');
  };

  const handleQuickAdd = async () => {
    const title = newTitle.trim();
    if (!title) return;
    setAdding(true);
    try {
      await apiClient.createTask({ title: toTitleCase(title) });
      setNewTitle('');
      refetch();
    } finally {
      setAdding(false);
    }
  };

  const toggleComplete = async (task: any) => {
    await apiClient.updateTask(task.id, { status: 'completed' });
    refetch();
  };

  const toggleImportant = async (task: any) => {
    await apiClient.updateTask(task.id, { is_important: !task.is_important });
    refetch();
  };

  // Lets whoever the task is assigned to (or an admin) flag that they're actively working on
  // it right now -- separate from due_date/priority, and separate from is_important (which is
  // manager-only). Anyone who can already edit the task can toggle this.
  const toggleBusy = async (task: any) => {
    await apiClient.updateTask(task.id, { status: task.status === 'in_progress' ? 'pending' : 'in_progress' });
    refetch();
  };

  return (
    <>
      <button
        type="button"
        onClick={toggleHidden}
        aria-label={hidden ? 'Show tasks' : 'Hide tasks'}
        className={`hidden lg:flex fixed top-1/2 -translate-y-1/2 z-50 items-center gap-1.5 bg-primary text-white rounded-l-md shadow-lg px-1.5 py-3 transition-[right] duration-300 ease-in-out ${
          hidden ? 'right-0' : 'right-80'
        }`}
      >
        <span className="[writing-mode:vertical-rl] rotate-180 text-xs font-semibold tracking-wide">Tasks</span>
        {myTasks.length > 0 && (
          <span className="inline-flex items-center justify-center min-w-[18px] h-[18px] px-1 text-[10px] font-bold bg-red-600 text-white rounded-full">
            {myTasks.length}
          </span>
        )}
      </button>

      <aside
        style={{ top: topOffset || undefined }}
        className={`hidden lg:flex fixed bottom-0 right-0 w-80 flex-col bg-white border-l border-gray-200 shadow-lg z-40 transition-transform duration-300 ease-in-out ${
          hidden ? 'translate-x-full' : 'translate-x-0'
        }`}
      >
        <div className="flex items-center justify-between px-4 py-3 border-b border-gray-200 flex-none">
          <h2 className="font-semibold text-gray-800">{canManageAll ? 'All Tasks' : 'My Tasks'}</h2>
          <button
            type="button"
            onClick={() => navigate('/tasks')}
            className="text-xs text-primary hover:underline font-medium"
          >
            View All
          </button>
        </div>

        <div className="p-3 border-b border-gray-200 flex-none flex gap-2">
          <input
            type="text"
            value={newTitle}
            onChange={(e) => setNewTitle(e.target.value)}
            onKeyDown={(e) => { if (e.key === 'Enter') handleQuickAdd(); }}
            placeholder="+ Add a task"
            disabled={adding}
            className="flex-1 min-w-0 px-2.5 py-1.5 text-sm border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary"
          />
          <button
            type="button"
            onClick={handleQuickAdd}
            disabled={adding || !newTitle.trim()}
            className="px-3 py-1.5 text-sm font-medium bg-primary text-white rounded-md disabled:opacity-50"
          >
            Add
          </button>
        </div>

        <div className="px-3 py-2 border-b border-gray-200 flex-none">
          <input
            type="text"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search tasks..."
            className="w-full px-2.5 py-1 text-xs border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary"
          />
        </div>

        <div className="flex-1 overflow-y-auto divide-y">
          {myTasks.length === 0 ? (
            <div className="text-center py-8 px-4 text-sm text-gray-500">
              {search ? 'No matching tasks' : 'Nothing here — add a task above.'}
            </div>
          ) : (
            myTasks.map((task: any) => (
              <div key={task.id} className={`p-3 flex items-start gap-2 ${task.status === 'in_progress' ? 'border-l-4 border-blue-400 bg-blue-50/40' : ''}`}>
                <input
                  type="checkbox"
                  checked={false}
                  onChange={() => toggleComplete(task)}
                  className="mt-1 flex-none"
                />
                <ImportantToggle active={!!task.is_important} canToggle={canManageAll} onToggle={() => toggleImportant(task)} size="sm" />
                <div
                  className={`min-w-0 flex-1 ${task.job_id ? 'cursor-pointer' : ''}`}
                  onClick={task.job_id ? () => navigate(`/jobs/${task.job_id}`) : undefined}
                  title={task.job_id ? 'Open this job' : undefined}
                >
                  {task.job_id && task.job_status && (
                    <span className={`inline-block text-[11px] px-1.5 py-0.5 rounded-full font-semibold mb-1 mr-1 ${taskJobStatusBadge(task.job_status).className}`}>
                      {taskJobStatusBadge(task.job_status).label}
                    </span>
                  )}
                  {task.customer_name && (
                    <span className="inline-block text-[11px] px-1.5 py-0.5 rounded-full font-semibold mb-1 bg-gray-100 text-gray-600">
                      {task.customer_name}
                    </span>
                  )}
                  <p className={`text-sm font-medium text-gray-800 break-words ${task.job_id ? 'hover:text-primary hover:underline' : ''}`}>{task.title}</p>
                  <div className="flex flex-wrap items-center gap-1.5 mt-1">
                    {task.due_date && (
                      <span
                        className={`inline-block text-[11px] px-1.5 py-0.5 rounded-full font-medium ${
                          isOverdue(task.due_date, task.status) ? 'bg-red-100 text-red-700' : 'bg-gray-100 text-gray-600'
                        }`}
                      >
                        Due {formatDate(task.due_date)}
                      </span>
                    )}
                    <button
                      type="button"
                      onClick={(e) => { e.stopPropagation(); toggleBusy(task); }}
                      className={`inline-flex items-center gap-1 text-[11px] px-1.5 py-0.5 rounded-full font-medium ${
                        task.status === 'in_progress' ? 'bg-blue-100 text-blue-700 hover:bg-blue-200' : 'bg-gray-100 text-gray-500 hover:bg-gray-200'
                      }`}
                    >
                      {task.status === 'in_progress' && <span className="w-1.5 h-1.5 rounded-full bg-blue-600 animate-pulse" />}
                      {task.status === 'in_progress' ? 'Working On This' : 'Mark As Busy'}
                    </button>
                    {task.status_changed_at && (
                      <span
                        className={`text-[11px] font-medium ${isStaleStatus(task.status_changed_at) ? 'text-red-600' : 'text-gray-400'}`}
                        title={`${task.status === 'in_progress' ? 'In progress' : 'Pending'} for ${formatElapsed(task.status_changed_at)}${isStaleStatus(task.status_changed_at) ? ` -- ${STALE_STATUS_DAYS}+ days, may need attention` : ''}`}
                      >
                        {isStaleStatus(task.status_changed_at) && '🚨 '}
                        {formatElapsed(task.status_changed_at)}
                      </span>
                    )}
                  </div>
                </div>
              </div>
            ))
          )}
        </div>
      </aside>
    </>
  );
}
