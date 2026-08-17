import { useNavigate } from 'react-router-dom';
import { z } from 'zod';
import { useForm } from '../hooks/useForm';
import { TextField, Button } from '../components/FormFields';
import { apiClient } from '../lib/api';

const loginSchema = z.object({
  username: z.string().min(1, 'Username is required'),
  password: z.string().min(1, 'Password is required'),
});

export function PortalLoginPage() {
  const navigate = useNavigate();
  const { values, errors, isSubmitting, submitError, handleChange, handleSubmit } = useForm(
    loginSchema,
    async (data) => {
      const response = await apiClient.login(data.username, data.password);
      const user = response.data.data.user;
      if (user.role !== 'client') {
        throw new Error('This login is for the customer portal only.');
      }
      localStorage.setItem('auth_token', response.data.data.token);
      localStorage.setItem('portal_customer_name', user.full_name || user.username);

      if (user.is_owner || !user.has_staff) {
        localStorage.setItem('portal_staff_name', user.full_name || user.username);
        localStorage.setItem('portal_staff_is_admin', '1');
        navigate('/portal');
      } else {
        localStorage.removeItem('portal_staff_name');
        localStorage.removeItem('portal_staff_pin');
        localStorage.removeItem('portal_staff_is_admin');
        navigate('/portal/select-staff');
      }
    }
  );

  return (
    <div className="min-h-screen bg-gradient-to-br from-teal-600 to-teal-800 flex items-center justify-center">
      <div className="bg-white rounded-lg shadow-2xl p-8 w-full max-w-md">
        <h1 className="text-3xl font-bold text-center mb-2 text-gray-800">Burn Computers</h1>
        <p className="text-center text-gray-500 mb-8">Customer Portal</p>

        {submitError && (
          <div className="mb-4 p-3 bg-red-100 border border-red-400 text-red-700 rounded">
            {submitError}
          </div>
        )}

        <form onSubmit={handleSubmit}>
          <TextField
            label="Username"
            name="username"
            type="text"
            value={values.username || ''}
            onChange={handleChange}
            error={errors.username}
            disabled={isSubmitting}
          />
          <TextField
            label="Password"
            name="password"
            type="password"
            value={values.password || ''}
            onChange={handleChange}
            error={errors.password}
            disabled={isSubmitting}
          />
          <Button type="submit" variant="primary" className="w-full" disabled={isSubmitting}>
            {isSubmitting ? 'Logging in...' : 'Login'}
          </Button>
        </form>
      </div>
    </div>
  );
}
