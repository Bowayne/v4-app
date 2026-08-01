import { useNavigate } from 'react-router-dom';
import { z } from 'zod';
import { useForm } from '../hooks/useForm';
import { TextField, Button } from '../components/FormFields';
import { apiClient } from '../lib/api';

const loginSchema = z.object({
  username: z.string().min(1, 'Username is required'),
  password: z.string().min(1, 'Password is required'),
});

export function LoginPage() {
  const navigate = useNavigate();
  const { values, errors, isSubmitting, submitError, handleChange, handleSubmit } = useForm(
    loginSchema,
    async (data) => {
      const response = await apiClient.login(data.username, data.password);
      localStorage.setItem('auth_token', response.data.token);
      navigate('/jobs');
    }
  );

  return (
    <div className="min-h-screen bg-gradient-to-br from-primary to-blue-700 flex items-center justify-center">
      <div className="bg-white rounded-lg shadow-2xl p-8 w-full max-w-md">
        <h1 className="text-3xl font-bold text-center mb-8 text-gray-800">
          Burn Portal V4
        </h1>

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

          <Button
            type="submit"
            variant="primary"
            className="w-full"
            disabled={isSubmitting}
          >
            {isSubmitting ? 'Logging in...' : 'Login'}
          </Button>
        </form>

        <p className="text-center text-sm text-gray-600 mt-4">
          For testing, use admin/admin (after creating superuser)
        </p>
      </div>
    </div>
  );
}
