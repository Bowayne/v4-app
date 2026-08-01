"""Business logic services for V4 core workflows."""

from django.utils import timezone
from django.db import transaction
from django.conf import settings
from core.models import Invoice, Quote, Payment, CustomerCredit, AuditLog, Job
from datetime import timedelta
import uuid


class QuoteService:
    """Service for Quote business logic (Document 04: Quote Workflow)."""

    @staticmethod
    def calculate_quote_totals(line_items, discount_type=None, discount_amount=0, vat_enabled=False):
        """Calculate quote totals from line items.

        RULE QUOTE-005: Tax Calculation (VAT-Aware)
        """
        subtotal_before = sum(item.get('amount', 0) for item in line_items)

        if discount_amount > subtotal_before:
            raise ValueError("Discount cannot exceed subtotal")

        subtotal_after = subtotal_before - discount_amount

        vat_rate = settings.VAT_RATE if vat_enabled else 0
        tax = subtotal_after * vat_rate
        total = subtotal_after + tax

        return {
            'subtotal_before_discount': subtotal_before,
            'subtotal_after_discount': subtotal_after,
            'tax_amount': tax,
            'quote_total': total,
        }

    @staticmethod
    def create_from_job_repairs(job):
        """Create quote from job's identified repairs.

        RULE QUOTE-003: Line Items Population (Auto-Suggest)
        """
        repairs = job.repairs.filter(deleted_at__isnull=True)
        line_items = []

        for repair in repairs:
            line_items.append({
                'description': f"{repair.fault_category or 'Repair'}: {repair.fault_description}",
                'quantity': 1,
                'rate': float(repair.estimated_cost or 0),
                'amount': float(repair.estimated_cost or 0),
            })

        return line_items

    @staticmethod
    def check_netr(job, quote_total):
        """Check if repair is economical (RULE JOB-005: NETR Detection).

        Not Economical to Repair: repair cost > 80% of device value
        """
        if not job.device.as_is_value:
            return None

        device_value = float(job.device.as_is_value)
        threshold = device_value * 0.8

        return quote_total >= threshold


class InvoiceService:
    """Service for Invoice business logic (Document 04: Invoice Workflow)."""

    @staticmethod
    def calculate_invoice_totals(line_items, discount_type=None, discount_amount=0, vat_enabled=False):
        """Calculate invoice totals from line items.

        RULE INVOICE-005: Tax Calculation on Invoice
        """
        return QuoteService.calculate_quote_totals(
            line_items, discount_type, discount_amount, vat_enabled
        )

    @staticmethod
    def create_from_quote(quote):
        """Create invoice from approved quote.

        RULE QUOTE-010: Converting Quote to Invoice
        """
        if quote.quote_status != 'approved':
            raise ValueError("Quote must be approved before converting to invoice")

        invoice_data = {
            'job': quote.job,
            'customer': quote.customer,
            'quote': quote,
            'invoice_date': timezone.now().date(),
            'due_date': timezone.now().date() + timedelta(days=0),  # Due on receipt
            'line_items_json': quote.line_items_json,
            'subtotal_before_discount': quote.subtotal_before_discount,
            'discount_type': quote.discount_type,
            'discount_amount': quote.discount_amount,
            'subtotal_after_discount': quote.subtotal_after_discount,
            'vat_enabled': quote.vat_enabled,
            'tax_amount': quote.tax_amount,
            'invoice_total': quote.quote_total,
            'amount_remaining': quote.quote_total,
        }

        return invoice_data

    @staticmethod
    def send_to_customer(invoice, customer_email=None):
        """Send invoice to customer via email.

        RULE INVOICE-008: Invoice Sending to Customer
        """
        email = customer_email or invoice.customer.email

        if not email:
            raise ValueError("Customer email not found")

        # TODO: Generate PDF and send email
        # For now, just mark as sent
        invoice.invoice_status = 'sent'
        invoice.sent_to_customer_email = email
        invoice.sent_timestamp = timezone.now()
        invoice.save()

        return invoice

    @staticmethod
    def check_overdue(invoice):
        """Check if invoice is overdue.

        RULE PAYMENT-009: Overdue Invoice Handling
        """
        if invoice.invoice_status in ['paid', 'void']:
            return False

        return invoice.due_date < timezone.now().date()


class PaymentService:
    """Service for Payment business logic (Document 04: Payment Workflow)."""

    @staticmethod
    @transaction.atomic
    def record_payment(invoice, payment_amount, payment_date, payment_method, user=None, **kwargs):
        """Record payment and handle overpayments.

        RULE PAYMENT-001: Payment Recording Requirements
        RULE PAYMENT-003: Full Payment
        RULE PAYMENT-005: Overpayment Handling
        """
        if payment_amount <= 0:
            raise ValueError("Payment amount must be greater than 0")

        if payment_date > timezone.now().date():
            raise ValueError("Payment date cannot be in the future")

        # Create payment record
        payment = Payment.objects.create(
            payment_uuid=str(uuid.uuid4()),
            invoice=invoice,
            customer=invoice.customer,
            payment_amount=payment_amount,
            payment_date=payment_date,
            payment_method=payment_method,
            **kwargs
        )

        # Update invoice
        invoice.amount_paid += payment_amount
        invoice.amount_remaining = invoice.invoice_total - invoice.amount_paid

        # Handle rounding errors (RULE PAYMENT-004: Rounding Errors)
        if abs(invoice.amount_remaining) <= 0.50:
            invoice.amount_remaining = 0
            invoice.invoice_status = 'paid'
        elif invoice.amount_remaining <= 0:
            # Overpayment (RULE PAYMENT-005)
            credit_amount = abs(invoice.amount_remaining)
            invoice.invoice_status = 'paid'
            invoice.amount_remaining = 0

            # Create or update customer credit
            credit, created = CustomerCredit.objects.update_or_create(
                customer=invoice.customer,
                defaults={
                    'credit_uuid': str(uuid.uuid4()),
                    'credit_amount': credit_amount,
                    'credit_source': 'overpayment',
                    'source_reference': payment.payment_uuid,
                    'expiry_date': timezone.now().date() + timedelta(days=365),
                }
            )
        elif invoice.amount_paid > 0:
            # Partial payment (RULE PAYMENT-006)
            invoice.invoice_status = 'partial'
        else:
            invoice.invoice_status = 'pending'

        invoice.payment_method_received = payment_method
        invoice.save()

        # Update customer total spent
        invoice.customer.total_spent += payment_amount
        invoice.customer.save()

        return payment

    @staticmethod
    @transaction.atomic
    def refund_payment(payment, refund_amount=None, refund_reason='', refund_method='credit-note'):
        """Refund or reverse a payment.

        RULE PAYMENT-007: Payment Reversal (Refund)
        """
        if refund_amount is None:
            refund_amount = payment.payment_amount

        if refund_amount <= 0 or refund_amount > payment.payment_amount:
            raise ValueError("Invalid refund amount")

        # Create refund payment record
        refund = Payment.objects.create(
            payment_uuid=str(uuid.uuid4()),
            invoice=payment.invoice,
            customer=payment.customer,
            payment_amount=-refund_amount,
            payment_date=timezone.now().date(),
            payment_method='refund',
            is_refund=True,
            refund_of=payment,
            refund_reason=refund_reason,
            refund_method=refund_method,
        )

        # Update invoice
        invoice = payment.invoice
        invoice.amount_paid -= refund_amount
        invoice.amount_remaining = invoice.invoice_total - invoice.amount_paid

        if invoice.amount_remaining > 0:
            invoice.invoice_status = 'pending' if invoice.amount_paid == 0 else 'partial'
        else:
            invoice.invoice_status = 'paid'

        invoice.save()

        # Update customer total spent
        invoice.customer.total_spent -= refund_amount
        invoice.customer.save()

        return refund

    @staticmethod
    def apply_customer_credit(invoice, credit_amount=None):
        """Apply customer credit to invoice.

        RULE PAYMENT-010: Customer Credit Application
        """
        try:
            credit = invoice.customer.credit
        except CustomerCredit.DoesNotExist:
            raise ValueError("Customer has no credit balance")

        if credit.is_expired:
            raise ValueError("Customer credit has expired")

        available_credit = min(credit.credit_amount, invoice.amount_remaining)

        if credit_amount is None:
            credit_amount = available_credit

        if credit_amount > available_credit:
            raise ValueError(f"Insufficient credit. Available: {available_credit}")

        # Apply credit as payment
        payment = PaymentService.record_payment(
            invoice,
            credit_amount,
            timezone.now().date(),
            'credit-note',
            payment_reference=f"Credit applied from {credit.credit_source}",
        )

        # Update credit balance
        credit.credit_amount -= credit_amount
        credit.save()

        return payment


class JobService:
    """Service for Job business logic (Document 04: Job Workflow)."""

    @staticmethod
    def transition_status(job, new_status, reason=''):
        """Transition job to new status.

        RULE JOB-004: Job Status Progression
        """
        valid_statuses = dict(Job._meta.get_field('job_status').choices)

        if new_status not in valid_statuses:
            raise ValueError(f"Invalid status: {new_status}")

        old_status = job.job_status
        job.job_status = new_status

        # Update dates based on status
        if new_status == 'diagnosis':
            job.diagnosis_date = timezone.now().date()
        elif new_status == 'completed':
            job.completion_date = timezone.now().date()
            job.warranty_expiry_date = timezone.now().date() + timedelta(days=job.warranty_period_days)

        job.save()

        return job

    @staticmethod
    def check_economical(job):
        """Check if repair is economical.

        RULE JOB-005: Not Economical to Repair (NETR) Detection
        """
        if not job.device.as_is_value:
            return None

        # Calculate total repair cost
        repairs = job.repairs.filter(deleted_at__isnull=True)
        repair_cost = sum(float(r.estimated_cost or 0) for r in repairs)

        device_value = float(job.device.as_is_value)
        threshold = device_value * 0.8

        return repair_cost < threshold  # True if economical, False if not
