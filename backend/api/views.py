from rest_framework import viewsets, status, filters
from rest_framework.decorators import action
from rest_framework.response import Response
from rest_framework.permissions import IsAuthenticated
from django.shortcuts import get_object_or_404
from django.utils import timezone
from django.db import transaction
from django.db.models import Q
from core.models import (
    Customer, Device, Job, Repair, Quote, Invoice, Payment,
    CustomerCredit, AuditLog
)
from .serializers import (
    CustomerSerializer, DeviceSerializer, JobSerializer, RepairSerializer,
    QuoteSerializer, InvoiceSerializer, PaymentSerializer,
    CustomerCreditSerializer, AuditLogSerializer
)
from business.services import QuoteService, InvoiceService, PaymentService
import json


class BaseViewSet(viewsets.ModelViewSet):
    """Base viewset with audit logging."""
    permission_classes = [IsAuthenticated]
    filter_backends = [filters.SearchFilter, filters.OrderingFilter]

    def log_action(self, action_type, affected_record, change_details=None, reason=None):
        """Log action to audit trail."""
        AuditLog.objects.create(
            action_type=action_type,
            affected_table=affected_record.__class__.__name__,
            affected_record_uuid=str(getattr(affected_record, f'{affected_record.__class__.__name__.lower()}_uuid', 'unknown')),
            user=self.request.user,
            action_description=f"{action_type} on {affected_record}",
            change_details_json=change_details,
            reason=reason,
            ip_address=self.get_client_ip(),
        )

    def get_client_ip(self):
        """Get client IP address."""
        x_forwarded_for = self.request.META.get('HTTP_X_FORWARDED_FOR')
        if x_forwarded_for:
            return x_forwarded_for.split(',')[0]
        return self.request.META.get('REMOTE_ADDR')


class CustomerViewSet(BaseViewSet):
    """ViewSet for Customer CRUD operations."""
    queryset = Customer.objects.filter(deleted_at__isnull=True)
    serializer_class = CustomerSerializer
    search_fields = ['name', 'phone', 'email']
    ordering_fields = ['name', 'created_at', 'last_job_date', 'credit_balance']
    ordering = ['-created_at']

    def perform_create(self, serializer):
        customer = serializer.save()
        self.log_action('create', customer, reason="New customer created")

    def perform_update(self, serializer):
        customer = serializer.save()
        self.log_action('update', customer, reason="Customer information updated")

    @action(detail=True, methods=['get'])
    def jobs(self, request, pk=None):
        """Get all jobs for a customer."""
        customer = self.get_object()
        jobs = customer.jobs.filter(deleted_at__isnull=True).order_by('-created_at')
        serializer = JobSerializer(jobs, many=True)
        return Response(serializer.data)

    @action(detail=True, methods=['get'])
    def invoices(self, request, pk=None):
        """Get all invoices for a customer."""
        customer = self.get_object()
        invoices = customer.invoices.filter(deleted_at__isnull=True).order_by('-created_at')
        serializer = InvoiceSerializer(invoices, many=True)
        return Response(serializer.data)


class DeviceViewSet(BaseViewSet):
    """ViewSet for Device CRUD operations."""
    queryset = Device.objects.filter(deleted_at__isnull=True)
    serializer_class = DeviceSerializer
    search_fields = ['brand', 'model', 'serial_number']
    ordering_fields = ['intake_date', 'device_type', 'brand']
    ordering = ['-intake_date']

    def perform_create(self, serializer):
        device = serializer.save()
        self.log_action('create', device, reason="New device intake")

    @action(detail=True, methods=['get'])
    def repair_history(self, request, pk=None):
        """Get repair history for a device."""
        device = self.get_object()
        jobs = device.jobs.filter(deleted_at__isnull=True).order_by('-completion_date')
        serializer = JobSerializer(jobs, many=True)
        return Response(serializer.data)


class JobViewSet(BaseViewSet):
    """ViewSet for Job CRUD operations."""
    queryset = Job.objects.filter(deleted_at__isnull=True)
    serializer_class = JobSerializer
    search_fields = ['device__brand', 'device__model', 'customer__name']
    ordering_fields = ['intake_date', 'job_status', 'assigned_technician']
    ordering = ['-intake_date']

    def perform_create(self, serializer):
        job = serializer.save(original_technician=self.request.user)
        self.log_action('create', job, reason="New job created")

    def perform_update(self, serializer):
        job = serializer.save()
        self.log_action('update', job, reason="Job updated")

    @action(detail=True, methods=['post'])
    def add_repair(self, request, pk=None):
        """Add a repair/fault to a job."""
        job = self.get_object()
        serializer = RepairSerializer(data=request.data)
        if serializer.is_valid():
            serializer.save(job=job)
            self.log_action('create', serializer.instance, reason="Repair added to job")
            return Response(serializer.data, status=status.HTTP_201_CREATED)
        return Response(serializer.errors, status=status.HTTP_400_BAD_REQUEST)

    @action(detail=True, methods=['post'])
    def change_status(self, request, pk=None):
        """Change job status."""
        job = self.get_object()
        new_status = request.data.get('new_status')
        reason = request.data.get('reason', '')

        if new_status not in dict(Job._meta.get_field('job_status').choices):
            return Response({'error': 'Invalid status'}, status=status.HTTP_400_BAD_REQUEST)

        old_status = job.job_status
        job.job_status = new_status

        # Update dates based on status
        if new_status == 'diagnosis':
            job.diagnosis_date = timezone.now().date()
        elif new_status == 'completed':
            job.completion_date = timezone.now().date()
            job.warranty_expiry_date = timezone.now().date() + timezone.timedelta(days=job.warranty_period_days)

        job.save()
        self.log_action('update', job, reason=f"Status changed from {old_status} to {new_status}: {reason}")

        serializer = self.get_serializer(job)
        return Response(serializer.data)

    @action(detail=True, methods=['get'])
    def repairs(self, request, pk=None):
        """Get all repairs for a job."""
        job = self.get_object()
        repairs = job.repairs.filter(deleted_at__isnull=True)
        serializer = RepairSerializer(repairs, many=True)
        return Response(serializer.data)


class QuoteViewSet(BaseViewSet):
    """ViewSet for Quote CRUD operations (Document 08: API Specification)."""
    queryset = Quote.objects.filter(deleted_at__isnull=True)
    serializer_class = QuoteSerializer
    search_fields = ['quote_number', 'customer__name']
    ordering_fields = ['quote_date', 'quote_status', 'quote_total']
    ordering = ['-quote_date']

    def perform_create(self, serializer):
        quote = serializer.save()
        self.log_action('create', quote, reason="New quote created")

    def perform_update(self, serializer):
        # Prevent editing after approval
        quote = self.get_object()
        if quote.quote_status in ['sent', 'approved', 'declined']:
            return Response(
                {'error': 'Cannot edit quote after it has been sent'},
                status=status.HTTP_409_CONFLICT
            )
        quote = serializer.save()
        self.log_action('update', quote, reason="Quote updated")

    @action(detail=True, methods=['post'])
    def send_to_customer(self, request, pk=None):
        """Send quote to customer (RULE QUOTE-008)."""
        quote = self.get_object()
        customer_email = request.data.get('customer_email') or quote.customer.email

        if not customer_email:
            return Response({'error': 'Customer email required'}, status=status.HTTP_400_BAD_REQUEST)

        quote.quote_status = 'sent'
        quote.save()

        # TODO: Send email to customer

        self.log_action('update', quote, reason=f"Quote sent to {customer_email}")
        serializer = self.get_serializer(quote)
        return Response(serializer.data)

    @action(detail=True, methods=['post'])
    def approve(self, request, pk=None):
        """Approve quote (RULE QUOTE-007)."""
        quote = self.get_object()

        if quote.quote_status != 'sent':
            return Response(
                {'error': 'Quote must be in "sent" status to approve'},
                status=status.HTTP_409_CONFLICT
            )

        quote.quote_status = 'approved'
        quote.approval_timestamp = timezone.now()
        quote.approval_method = 'manager-approval'
        quote.approved_by_manager = self.request.user
        quote.save()

        self.log_action('update', quote, reason="Quote approved by manager")
        serializer = self.get_serializer(quote)
        return Response(serializer.data)

    @action(detail=True, methods=['post'])
    def decline(self, request, pk=None):
        """Decline quote (RULE QUOTE-009)."""
        quote = self.get_object()
        decline_reason = request.data.get('decline_reason', '')

        quote.quote_status = 'declined'
        quote.save()

        self.log_action('update', quote, reason=f"Quote declined: {decline_reason}")
        serializer = self.get_serializer(quote)
        return Response(serializer.data)


class InvoiceViewSet(BaseViewSet):
    """ViewSet for Invoice CRUD operations (Document 08: API Specification)."""
    queryset = Invoice.objects.filter(deleted_at__isnull=True)
    serializer_class = InvoiceSerializer
    search_fields = ['invoice_number', 'customer__name']
    ordering_fields = ['invoice_date', 'due_date', 'invoice_status', 'invoice_total']
    ordering = ['-invoice_date']

    def perform_create(self, serializer):
        invoice = serializer.save()
        self.log_action('create', invoice, reason="New invoice created")

    @transaction.atomic
    def perform_update(self, serializer):
        # Prevent editing after payment
        invoice = self.get_object()
        if invoice.amount_paid > 0:
            return Response(
                {'error': 'Cannot edit invoice after payment received'},
                status=status.HTTP_409_CONFLICT
            )
        invoice = serializer.save()
        self.log_action('update', invoice, reason="Invoice updated")

    @action(detail=True, methods=['post'])
    def send_to_customer(self, request, pk=None):
        """Send invoice to customer (RULE INVOICE-008)."""
        invoice = self.get_object()
        customer_email = request.data.get('customer_email') or invoice.customer.email

        if not customer_email:
            return Response({'error': 'Customer email required'}, status=status.HTTP_400_BAD_REQUEST)

        invoice.invoice_status = 'sent'
        invoice.sent_to_customer_email = customer_email
        invoice.sent_timestamp = timezone.now()
        invoice.save()

        # TODO: Generate PDF and send email

        self.log_action('update', invoice, reason=f"Invoice sent to {customer_email}")
        serializer = self.get_serializer(invoice)
        return Response(serializer.data)

    @action(detail=True, methods=['post'])
    def void(self, request, pk=None):
        """Void an invoice (RULE INVOICE-009)."""
        invoice = self.get_object()
        void_reason = request.data.get('void_reason', '')

        if not void_reason:
            return Response({'error': 'Reason for voiding is required'}, status=status.HTTP_400_BAD_REQUEST)

        invoice.invoice_status = 'void'
        invoice.save()

        # Handle any payments
        if invoice.amount_paid > 0:
            # TODO: Create refund or credit
            pass

        self.log_action('update', invoice, reason=f"Invoice voided: {void_reason}")
        serializer = self.get_serializer(invoice)
        return Response(serializer.data)


class PaymentViewSet(BaseViewSet):
    """ViewSet for Payment CRUD operations (Document 08: API Specification)."""
    queryset = Payment.objects.filter(deleted_at__isnull=True)
    serializer_class = PaymentSerializer
    search_fields = ['invoice__invoice_number', 'customer__name']
    ordering_fields = ['payment_date', 'payment_amount']
    ordering = ['-payment_date']

    @transaction.atomic
    def perform_create(self, serializer):
        """Record payment and update invoice status."""
        payment = serializer.save()
        invoice = payment.invoice

        # Update invoice amounts
        invoice.amount_paid += payment.payment_amount
        invoice.amount_remaining = invoice.invoice_total - invoice.amount_paid

        # Determine invoice status (RULE PAYMENT-003)
        if invoice.amount_remaining <= 0:
            # Full payment received
            invoice.invoice_status = 'paid'
            # Create credit if overpayment (RULE PAYMENT-005)
            if invoice.amount_remaining < 0:
                credit_amount = abs(invoice.amount_remaining)
                CustomerCredit.objects.update_or_create(
                    customer=invoice.customer,
                    defaults={
                        'credit_amount': credit_amount,
                        'credit_source': 'overpayment',
                        'source_reference': payment.payment_uuid,
                    }
                )
            invoice.amount_remaining = max(0, invoice.amount_remaining)
        else:
            invoice.invoice_status = 'partial'

        invoice.payment_method_received = payment.payment_method
        invoice.save()

        # Update customer denormalized fields
        invoice.customer.total_spent += payment.payment_amount
        invoice.customer.save()

        self.log_action('create', payment, reason=f"Payment of {payment.payment_amount} recorded")

        serializer = PaymentSerializer(payment)
        return Response(serializer.data, status=status.HTTP_201_CREATED)

    @transaction.atomic
    @action(detail=True, methods=['post'])
    def refund(self, request, pk=None):
        """Refund a payment (RULE PAYMENT-007)."""
        original_payment = self.get_object()
        refund_amount = request.data.get('refund_amount', original_payment.payment_amount)
        refund_reason = request.data.get('refund_reason', '')
        refund_method = request.data.get('refund_method', 'credit-note')

        if refund_amount <= 0 or refund_amount > original_payment.payment_amount:
            return Response({'error': 'Invalid refund amount'}, status=status.HTTP_400_BAD_REQUEST)

        # Create refund payment record
        refund_payment = Payment.objects.create(
            payment_uuid=str(__import__('uuid').uuid4()),
            invoice=original_payment.invoice,
            customer=original_payment.customer,
            payment_amount=-refund_amount,
            payment_date=timezone.now().date(),
            payment_method='refund',
            is_refund=True,
            refund_of=original_payment,
            refund_reason=refund_reason,
            refund_method=refund_method,
        )

        # Update invoice
        invoice = original_payment.invoice
        invoice.amount_paid -= refund_amount
        invoice.amount_remaining = invoice.invoice_total - invoice.amount_paid

        if invoice.amount_remaining > 0:
            invoice.invoice_status = 'pending' if invoice.amount_paid == 0 else 'partial'
        else:
            invoice.invoice_status = 'paid'

        invoice.save()

        self.log_action('create', refund_payment, reason=f"Refund of {refund_amount} issued: {refund_reason}")

        serializer = self.get_serializer(refund_payment)
        return Response(serializer.data, status=status.HTTP_201_CREATED)
