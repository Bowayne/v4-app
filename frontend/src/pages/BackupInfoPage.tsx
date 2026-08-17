import { Layout } from '../components/Layout';

export function BackupInfoPage() {
  return (
    <Layout>
      <div className="max-w-3xl mx-auto">
        <h1 className="text-3xl font-bold mb-6">Backups</h1>

        <div className="bg-white p-6 rounded-lg shadow mb-6">
          <h2 className="text-lg font-bold mb-2">V4 (this system)</h2>
          <div className="mb-3 p-3 rounded border border-red-300 bg-red-50 text-sm text-red-800">
            <strong>Confirmed via cPanel (checked 2026-08-04):</strong> No automated backups are enabled on
            this Afrihost hosting account. cPanel's own Backup page states: "You do not have any
            automatically generated backups that are currently available. Your server administrator or
            server owner must enable this feature." Only manual, on-demand Full/Home Directory backups are
            available (cPanel &rarr; Backup) — nothing runs on a schedule today. This means V4's MySQL
            database (and the whole hosting account) has no ongoing backup coverage.
          </div>
          <p className="text-sm text-gray-700">
            <strong>Database:</strong> burncisn_Burn_Portal_V4_Central (MySQL)<br />
            <strong>Hosting:</strong> Afrihost shared hosting, same account as V3
          </p>
        </div>

        <div className="bg-white p-6 rounded-lg shadow mb-6">
          <h2 className="text-lg font-bold mb-2">V3 (legacy desktop app)</h2>
          <p className="text-sm text-gray-700 mb-3">
            <code>server.py</code> (the V3 desktop app) runs its own daily automatic backup of{' '}
            <code>burn_portal_v3.sqlite3</code>, on whichever computer has the desktop app running.
          </p>
          <ul className="list-disc list-inside text-sm text-gray-700 space-y-1 mb-3">
            <li>Schedule: once per day, automatically, while the desktop app is running (checked on startup and periodically — first launch of the day triggers it)</li>
            <li>Retention: keeps the last 30 daily auto-backups; manual "Backup Now" backups are never auto-deleted</li>
            <li>Storage location: local <code>backups/</code> folder next to the app, as <code>burn_portal_v3_auto_*.sqlite3</code> files</li>
            <li>Staff can also trigger a manual backup on demand ("Backup Now" in the V3 admin UI), and download any backup file (admin login required)</li>
          </ul>
          <div className="p-3 rounded border border-amber-300 bg-amber-50 text-sm text-amber-800">
            Dropbox / cloud-sync details for these backup files are not yet confirmed here — if the
            backups folder is inside a Dropbox-synced folder on the shop PC, note the folder path and
            account below once confirmed, so this stays accurate.
          </div>
        </div>

        <div className="bg-white p-6 rounded-lg shadow">
          <h2 className="text-lg font-bold mb-2">Still to confirm / act on</h2>
          <ul className="list-disc list-inside text-sm text-gray-700 space-y-1">
            <li>Which Dropbox account / folder path the V3 backups sync to (if any)</li>
            <li><strong>V4's MySQL database has zero backup coverage right now</strong> — needs a daily export routine (e.g. a scheduled <code>mysqldump</code> via cron, uploaded to cloud storage) set up</li>
            <li>Ask Afrihost support whether automatic account backups can be enabled on this plan, or whether it's manual-only by design</li>
          </ul>
        </div>
      </div>
    </Layout>
  );
}
