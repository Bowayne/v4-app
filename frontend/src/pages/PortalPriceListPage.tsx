import { useEffect, useState } from 'react';
import { PortalLayout } from '../components/PortalLayout';
import { useQuery } from '../hooks/useQuery';
import { apiClient } from '../lib/api';
import { formatCurrency, toTitleCase } from '../lib/format';

// Free-collection booking countdown: "Adding booking in mm:ss" with a Cancel option. The
// server sends seconds_remaining (computed via TIMESTAMPDIFF against the DB's own NOW(), not
// a raw convert_at timestamp) as of `fetchedAtMs`; counting down locally from there sidesteps
// any browser/server timezone mismatch entirely. Once it hits zero the row stays put (still
// showing 00:00 / Cancel) until the next bookings refetch confirms the server-side
// auto-conversion actually ran and the row disappears -- BookingConverter runs lazily (no cron
// on this host), so there can be a few seconds of lag between the visual countdown ending and
// the row vanishing.
function BookingCountdownRow({ booking, now, fetchedAtMs, onCancel }: { booking: any; now: number; fetchedAtMs: number; onCancel: (id: number) => void }) {
  const elapsedSeconds = Math.floor((now - fetchedAtMs) / 1000);
  const totalSeconds = Math.max(0, booking.seconds_remaining - elapsedSeconds);
  const mm = String(Math.floor(totalSeconds / 60)).padStart(2, '0');
  const ss = String(totalSeconds % 60).padStart(2, '0');

  return (
    <div className="flex items-center justify-between gap-3 px-4 py-3 bg-amber-50 border border-amber-200 rounded-lg">
      <div>
        <p className="font-medium text-gray-800">{booking.item_type} &mdash; Stock Code {booking.stock_code}</p>
        <p className="text-sm text-amber-700">
          {totalSeconds > 0 ? `Adding booking in ${mm}:${ss}` : 'Adding booking...'}
        </p>
      </div>
      <button
        type="button"
        onClick={() => onCancel(booking.id)}
        className="px-3 py-1.5 bg-white border border-gray-300 text-sm font-medium rounded-md hover:bg-gray-100"
      >
        Cancel
      </button>
    </div>
  );
}

export function PortalPriceListPage() {
  const { data, isLoading, error } = useQuery<{ name: string; tree: any[] }>(() => apiClient.getPortalPriceList());
  const { data: bookings, refetch: refetchBookings } = useQuery<any[]>(() => apiClient.getPortalBookings(), [], { refetchInterval: 15000 });
  const [path, setPath] = useState<any[]>([]);
  const [itemType, setItemType] = useState('');
  const [stockCode, setStockCode] = useState('');
  const [booking, setBooking] = useState(false);
  const [bookingError, setBookingError] = useState<string | null>(null);
  const [now, setNow] = useState(() => Date.now());
  const [bookingsFetchedAt, setBookingsFetchedAt] = useState(() => Date.now());

  // Drives the live "mm:ss" countdown on each pending booking row -- the row's own remaining
  // time is derived from `now` vs. when its seconds_remaining snapshot was fetched.
  useEffect(() => {
    const interval = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(interval);
  }, []);

  useEffect(() => {
    setBookingsFetchedAt(Date.now());
  }, [bookings]);

  const tree = data?.tree || [];
  const current = path.length > 0 ? path[path.length - 1] : null;
  const options = current ? current.children || [] : tree;
  const atOutcome = current && !!current.is_outcome;

  const choose = (node: any) => setPath([...path, node]);
  const goBack = () => setPath(path.slice(0, -1));
  const startOver = () => {
    setPath([]);
    setItemType('');
    setStockCode('');
    setBookingError(null);
  };

  const handleCollectForRepair = async () => {
    const finalItemType = toTitleCase(itemType.trim() || path[0]?.answer_label || '');
    const finalStockCode = stockCode.trim();
    if (!finalItemType || !finalStockCode) {
      setBookingError('Please select an item type and enter a stock code.');
      return;
    }
    setBooking(true);
    setBookingError(null);
    try {
      await apiClient.createPortalBooking({
        item_type: finalItemType,
        stock_code: finalStockCode,
        price_min: current?.price_min ?? null,
        price_max: current?.price_max ?? null,
        outcome_notes: current?.notes ?? null,
      });
      refetchBookings();
      startOver();
    } catch (err: any) {
      setBookingError(err?.response?.data?.message || 'Could not start the booking. Please try again.');
    } finally {
      setBooking(false);
    }
  };

  const handleCancelBooking = async (id: number) => {
    try {
      await apiClient.cancelPortalBooking(id);
      refetchBookings();
    } catch (err: any) {
      alert(err?.response?.data?.message || 'Could not cancel this booking. Please try again.');
    }
  };

  const pendingBookings = bookings || [];

  return (
    <PortalLayout>
      <div className="space-y-6">
        <h1 className="text-3xl font-bold">Pricing and Bookings</h1>
        <p className="text-sm text-gray-600 -mt-4">
          Get an estimated price for your repair. Answer a few quick questions — if you're not sure about
          something, just pick "Not Sure" and we'll keep the estimate wide.
        </p>

        {pendingBookings.length > 0 && (
          <div className="space-y-2">
            <h2 className="text-sm font-semibold text-gray-700">Pending Bookings</h2>
            {pendingBookings.map((b: any) => (
              <BookingCountdownRow key={b.id} booking={b} now={now} fetchedAtMs={bookingsFetchedAt} onCancel={handleCancelBooking} />
            ))}
          </div>
        )}

        {isLoading ? (
          <div className="text-center py-12 text-gray-600">Loading price list...</div>
        ) : error ? (
          <div className="p-4 bg-red-100 border border-red-400 text-red-700 rounded">{error}</div>
        ) : tree.length === 0 ? (
          <div className="text-center py-12 text-gray-600">No price list is available yet.</div>
        ) : (
          <div className="bg-white p-6 rounded-lg shadow">
            {path.length > 0 && (
              <div className="flex items-center gap-2 flex-wrap text-sm text-gray-500 mb-4">
                {path.map((p, i) => (
                  <span key={p.id}>
                    {i > 0 && <span className="mx-1">›</span>}
                    {p.answer_label}
                  </span>
                ))}
              </div>
            )}

            {atOutcome ? (
              <div className="space-y-4">
                <div className="p-5 bg-teal-50 border border-teal-200 rounded-lg">
                  <p className="text-sm text-gray-600 mb-1">Estimated Price</p>
                  <p className="text-3xl font-bold text-teal-700">
                    {formatCurrency(current.price_min)} – {formatCurrency(current.price_max)}
                  </p>
                  {current.confidence_percent != null && (
                    <p className="text-sm text-gray-600 mt-2">~{current.confidence_percent}% confidence based on the information given</p>
                  )}
                  {current.notes && <p className="text-sm text-gray-700 mt-2">{current.notes}</p>}
                  <p className="text-xs text-gray-500 mt-3 italic">
                    This is a rough estimate — the actual cost can be less or more once the device is assessed in person.
                  </p>
                </div>

                <div className="p-5 bg-gray-50 border border-gray-200 rounded-lg space-y-3">
                  <p className="font-semibold">Book This Item In For Free Collection</p>
                  <p className="text-sm text-gray-600">
                    We'll hold this booking for one hour so you can cancel it if you change your mind. After that, it's
                    automatically added to our jobs with status "Pending Free Collection" so we can arrange pickup.
                  </p>
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                      <label className="block text-sm font-medium text-gray-700 mb-1">Item Type</label>
                      <input
                        type="text"
                        value={itemType || path[0]?.answer_label || ''}
                        onChange={(e) => setItemType(e.target.value)}
                        onBlur={(e) => setItemType(toTitleCase(e.target.value))}
                        className="w-full border border-gray-300 rounded-md px-3 py-2"
                      />
                    </div>
                    <div>
                      <label className="block text-sm font-medium text-gray-700 mb-1">Stock Code</label>
                      <input
                        type="text"
                        value={stockCode}
                        onChange={(e) => setStockCode(e.target.value)}
                        className="w-full border border-gray-300 rounded-md px-3 py-2"
                        placeholder="e.g. 034"
                      />
                    </div>
                  </div>
                  {bookingError && <p className="text-sm text-red-600">{bookingError}</p>}
                  <button
                    type="button"
                    disabled={booking}
                    onClick={handleCollectForRepair}
                    className="px-4 py-2 bg-teal-600 text-white text-sm font-medium rounded-md hover:bg-teal-700 disabled:opacity-50"
                  >
                    {booking ? 'Booking...' : 'Please Collect for Repair'}
                  </button>
                </div>

                <div className="flex gap-2">
                  <button type="button" onClick={goBack} className="px-4 py-2 bg-gray-100 text-gray-700 text-sm font-medium rounded-md hover:bg-gray-200">
                    Back
                  </button>
                  <button type="button" onClick={startOver} className="px-4 py-2 bg-teal-600 text-white text-sm font-medium rounded-md hover:bg-teal-700">
                    Start Over
                  </button>
                </div>
              </div>
            ) : (
              <div className="space-y-3">
                {current?.question_label && <p className="font-semibold text-lg mb-2">{current.question_label}</p>}
                {!current && <p className="font-semibold text-lg mb-2">What do you need help with?</p>}
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  {options.map((opt: any) => (
                    <button
                      key={opt.id}
                      type="button"
                      onClick={() => choose(opt)}
                      className="text-left px-4 py-3 border border-gray-300 rounded-lg hover:border-teal-500 hover:bg-teal-50 transition"
                    >
                      <span className="font-medium">{opt.answer_label}</span>
                    </button>
                  ))}
                </div>
                {path.length > 0 && (
                  <button type="button" onClick={goBack} className="mt-3 px-4 py-2 bg-gray-100 text-gray-700 text-sm font-medium rounded-md hover:bg-gray-200">
                    Back
                  </button>
                )}
              </div>
            )}
          </div>
        )}
      </div>
    </PortalLayout>
  );
}
