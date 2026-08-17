import { useState, useEffect } from 'react';
import { useNavigate } from 'react-router-dom';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { Button } from '../components/FormFields';

export function PortalSelectStaffPage() {
  const navigate = useNavigate();
  const customerName = localStorage.getItem('portal_customer_name') || 'Customer Portal';
  const [selectedStaff, setSelectedStaff] = useState('');
  const [pin, setPin] = useState('');
  const [error, setError] = useState('');
  const [submitting, setSubmitting] = useState(false);

  const { data: staffList, isLoading } = useQuery<any[]>(() => apiClient.getPortalStaff(), []);

  const handleContinueAsOwner = () => {
    localStorage.setItem('portal_staff_name', customerName);
    localStorage.setItem('portal_staff_is_admin', '1');
    navigate('/portal');
  };

  const noStaffOnFile = !isLoading && (!staffList || staffList.length === 0);

  // If staff list is empty once loaded, automatically proceed as Owner. This must run as an
  // effect, not inline during render -- calling navigate() (a state update on the router)
  // synchronously in the render body triggers React's "Cannot update a component while
  // rendering a different component" warning and can produce inconsistent double-navigation.
  useEffect(() => {
    if (noStaffOnFile) handleContinueAsOwner();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [noStaffOnFile]);

  if (noStaffOnFile) return null;

  const handleVerify = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');
    if (!selectedStaff) {
      setError('Please select your staff name.');
      return;
    }
    if (!pin.trim()) {
      setError('Please enter your PIN.');
      return;
    }

    setSubmitting(true);
    try {
      const res = await apiClient.verifyPortalStaff({ name: selectedStaff, pin: pin.trim() });
      const staffData = res.data?.data || res.data;
      localStorage.setItem('portal_staff_name', selectedStaff);
      localStorage.setItem('portal_staff_pin', pin.trim());
      localStorage.setItem('portal_staff_is_admin', staffData?.is_admin !== undefined ? String(staffData.is_admin) : '1');
      navigate('/portal');
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Incorrect PIN for selected staff member.');
    } finally {
      setSubmitting(false);
    }
  };

  const handleLogout = () => {
    localStorage.removeItem('auth_token');
    localStorage.removeItem('portal_customer_name');
    localStorage.removeItem('portal_staff_name');
    localStorage.removeItem('portal_staff_pin');
    localStorage.removeItem('portal_staff_is_admin');
    navigate('/portal/login');
  };

  return (
    <div className="min-h-screen bg-gradient-to-br from-teal-600 to-teal-800 flex items-center justify-center p-4">
      <div className="bg-white rounded-lg shadow-2xl p-8 w-full max-w-md">
        <h1 className="text-2xl font-bold text-center text-gray-800 mb-1">Burn Computers</h1>
        <p className="text-center text-teal-700 font-semibold mb-2">{customerName}</p>
        <p className="text-center text-xs text-gray-500 mb-6">Staff Member Verification (Step 2 of 2)</p>

        {error && (
          <div className="mb-4 p-3 bg-red-100 border border-red-400 text-red-700 rounded text-sm">
            {error}
          </div>
        )}

        {isLoading ? (
          <p className="text-center text-sm text-gray-500 py-4">Loading staff members...</p>
        ) : (
          <form onSubmit={handleVerify} className="space-y-4">
            <div>
              <label className="block text-sm font-medium text-gray-700 mb-1">Staff Member Name</label>
              <select
                value={selectedStaff}
                onChange={(e) => setSelectedStaff(e.target.value)}
                className="w-full px-3 py-2 border border-gray-300 rounded-md text-sm focus:ring-1 focus:ring-teal-500"
                disabled={submitting}
              >
                <option value="">-- Select your name --</option>
                {(staffList || []).map((s: any) => (
                  <option key={s.id} value={s.name}>
                    {s.name}
                  </option>
                ))}
              </select>
            </div>

            <div>
              <label className="block text-sm font-medium text-gray-700 mb-1">Staff PIN</label>
              <input
                type="password"
                inputMode="numeric"
                placeholder="Enter PIN"
                value={pin}
                onChange={(e) => setPin(e.target.value)}
                className="w-full px-3 py-2 border border-gray-300 rounded-md text-sm font-mono focus:ring-1 focus:ring-teal-500"
                disabled={submitting}
              />
            </div>

            <Button type="submit" variant="primary" className="w-full" disabled={submitting}>
              {submitting ? 'Verifying PIN...' : 'Continue to Portal'}
            </Button>

            <div className="pt-2 border-t border-gray-200 flex flex-col gap-2">
              <button
                type="button"
                onClick={handleContinueAsOwner}
                className="w-full py-2 text-xs font-semibold text-teal-800 bg-teal-50 border border-teal-200 rounded hover:bg-teal-100"
              >
                Continue as Main Account Owner
              </button>

              <button
                type="button"
                onClick={handleLogout}
                className="w-full text-center text-xs text-gray-500 hover:text-gray-700"
              >
                Sign out of {customerName}
              </button>
            </div>
          </form>
        )}
      </div>
    </div>
  );
}
