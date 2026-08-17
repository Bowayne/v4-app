import { useState } from 'react';
import { z } from 'zod';

export function useForm<T extends z.ZodSchema>(
  schema: T,
  onSubmit: (data: z.infer<T>) => Promise<void> | void
) {
  type FormData = z.infer<T>;
  const [values, setValues] = useState<Partial<FormData>>({});
  const [errors, setErrors] = useState<Partial<Record<keyof FormData, string>>>({});
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [submitError, setSubmitError] = useState('');

  const handleChange = (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>) => {
    const { name, value } = e.target;
    setValues((prev) => ({ ...prev, [name]: value }));
    if (errors[name as keyof FormData]) {
      setErrors((prev) => ({ ...prev, [name]: undefined }));
    }
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setSubmitError('');
    setErrors({});
    setIsSubmitting(true);

    try {
      const validated = schema.parse(values);
      await onSubmit(validated);
    } catch (error) {
      if (error instanceof z.ZodError) {
        const newErrors: Partial<Record<keyof FormData, string>> = {};
        error.errors.forEach((err) => {
          const path = err.path[0] as keyof FormData;
          newErrors[path] = err.message;
        });
        setErrors(newErrors);
      } else {
        const err = error as any;
        setSubmitError(err?.response?.data?.message || err?.message || 'An error occurred');
      }
    } finally {
      setIsSubmitting(false);
    }
  };

  const setValue = (key: keyof FormData, value: any) => {
    setValues((prev) => ({ ...prev, [key]: value }));
  };

  return {
    values: values as Partial<FormData>,
    errors,
    isSubmitting,
    submitError,
    handleChange,
    handleSubmit,
    setValue,
  };
}
