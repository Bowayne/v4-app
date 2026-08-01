from rest_framework import serializers
from core.models import (
    Customer, Device, Job, Repair, Quote, Invoice, Payment,
    CustomerCredit, AuditLog
)
from django.contrib.auth.models import User
from django.utils import timezone
import uuid


class UserSerializer(serializers.ModelSerializer):
    class Meta:
        model = User
        fields = ['id', 'username', 'email', 'first_name', 'last_name']
        read_only_fields = ['id']


class CustomerSerializer(serializers.ModelSerializer):
    """Serialize customer data."""

    class Meta:
        model = Customer
        fields = [
            'customer_uuid', 'name', 'phone', 'email', 'address',
            'contact_method_preference', 'allow_email_contact', 'allow_sms_contact',
            'allow_whatsapp_contact', 'whatsapp_phone', 'credit_balance', 'total_spent',
            'last_job_date', 'notes', 'created_at', 'updated_at'
        ]
        read_only_fields = ['customer_uuid', 'created_at', 'updated_at', 'credit_balance', 'total_spent']

    def create(self, validated_data):
        validated_data['customer_uuid'] = str(uuid.uuid4())
        return super().create(validated_data)


class DeviceSerializer(serializers.ModelSerializer):
    """Serialize device data."""
    current_owner = CustomerSerializer(read_only=True)
    current_owner_uuid = serializers.CharField(write_only=True, required=False, allow_blank=True)

    class Meta:
        model = Device
        fields = [
            'device_uuid', 'device_type', 'brand', 'model', 'serial_number', 'color',
            'intake_date', 'intake_condition', 'current_owner', 'current_owner_uuid',
            'device_status', 'specs_json', 'as_is_value', 'as_is_value_date',
            'as_is_value_method', 'as_is_value_confidence', 'after_repair_value',
            'after_repair_value_date', 'tags', 'warranty_expiry', 'notes',
            'created_at', 'updated_at'
        ]
        read_only_fields = ['device_uuid', 'created_at', 'updated_at']

    def create(self, validated_data):
        validated_data['device_uuid'] = str(uuid.uuid4())
        if 'current_owner_uuid' in validated_data:
            owner_uuid = validated_data.pop('current_owner_uuid')
            if owner_uuid:
                validated_data['current_owner'] = Customer.objects.get(customer_uuid=owner_uuid)
        return super().create(validated_data)


class RepairSerializer(serializers.ModelSerializer):
    """Serialize repair/fault data."""

    class Meta:
        model = Repair
        fields = [
            'repair_uuid', 'job', 'fault_category', 'fault_description', 'fault_severity',
            'repair_status', 'estimated_cost', 'actual_cost', 'estimated_time', 'actual_time',
            'parts_used', 'is_warrantied', 'labor_cost', 'notes', 'created_at', 'updated_at'
        ]
        read_only_fields = ['repair_uuid', 'created_at', 'updated_at']

    def create(self, validated_data):
        validated_data['repair_uuid'] = str(uuid.uuid4())
        return super().create(validated_data)


class QuoteSerializer(serializers.ModelSerializer):
    """Serialize quote data with calculation validation."""

    class Meta:
        model = Quote
        fields = [
            'quote_uuid', 'quote_number', 'job', 'customer', 'quote_date', 'valid_until_date',
            'quote_status', 'line_items_json', 'subtotal_before_discount', 'discount_type',
            'discount_amount', 'discount_reason', 'subtotal_after_discount', 'vat_enabled',
            'vat_rate', 'tax_amount', 'quote_total', 'approved_by_customer_email',
            'approved_by_manager', 'approval_timestamp', 'approval_method', 'created_at', 'updated_at'
        ]
        read_only_fields = [
            'quote_uuid', 'quote_number', 'subtotal_before_discount', 'subtotal_after_discount',
            'tax_amount', 'quote_total', 'created_at', 'updated_at'
        ]

    def validate(self, data):
        """Validate quote totals match calculations."""
        line_items = data.get('line_items_json', [])
        if not line_items:
            raise serializers.ValidationError("Quote must have at least one line item")

        # Calculate totals
        subtotal = sum(item.get('amount', 0) for item in line_items)
        discount = data.get('discount_amount', 0)
        subtotal_after_discount = subtotal - discount

        if discount > subtotal:
            raise serializers.ValidationError("Discount cannot exceed subtotal")

        tax_rate = data.get('vat_rate', 0.15) if data.get('vat_enabled') else 0
        tax = subtotal_after_discount * tax_rate
        total = subtotal_after_discount + tax

        data['subtotal_before_discount'] = subtotal
        data['subtotal_after_discount'] = subtotal_after_discount
        data['tax_amount'] = tax
        data['quote_total'] = total

        return data

    def create(self, validated_data):
        validated_data['quote_uuid'] = str(uuid.uuid4())
        # Generate quote number
        last_quote = Quote.objects.order_by('-created_at').first()
        next_number = 1 if not last_quote else int(last_quote.quote_number.split('-')[1]) + 1
        validated_data['quote_number'] = f"QT-{next_number:06d}"
        return super().create(validated_data)


class InvoiceSerializer(serializers.ModelSerializer):
    """Serialize invoice data with calculation validation."""

    class Meta:
        model = Invoice
        fields = [
            'invoice_uuid', 'invoice_number', 'job', 'customer', 'quote', 'invoice_date',
            'due_date', 'invoice_status', 'line_items_json', 'subtotal_before_discount',
            'discount_type', 'discount_amount', 'discount_reason', 'subtotal_after_discount',
            'vat_enabled', 'vat_rate', 'tax_amount', 'invoice_total', 'amount_paid',
            'amount_remaining', 'payment_terms', 'payment_method_received',
            'sent_to_customer_email', 'sent_timestamp', 'created_at', 'updated_at'
        ]
        read_only_fields = [
            'invoice_uuid', 'invoice_number', 'subtotal_before_discount', 'subtotal_after_discount',
            'tax_amount', 'invoice_total', 'amount_remaining', 'created_at', 'updated_at'
        ]

    def validate(self, data):
        """Validate invoice totals match calculations."""
        line_items = data.get('line_items_json', [])
        if not line_items:
            raise serializers.ValidationError("Invoice must have at least one line item")

        # Calculate totals
        subtotal = sum(item.get('amount', 0) for item in line_items)
        discount = data.get('discount_amount', 0)
        subtotal_after_discount = subtotal - discount

        if discount > subtotal:
            raise serializers.ValidationError("Discount cannot exceed subtotal")

        tax_rate = data.get('vat_rate', 0.15) if data.get('vat_enabled') else 0
        tax = subtotal_after_discount * tax_rate
        total = subtotal_after_discount + tax

        data['subtotal_before_discount'] = subtotal
        data['subtotal_after_discount'] = subtotal_after_discount
        data['tax_amount'] = tax
        data['invoice_total'] = total
        data['amount_remaining'] = total

        return data

    def create(self, validated_data):
        validated_data['invoice_uuid'] = str(uuid.uuid4())
        # Generate invoice number
        last_invoice = Invoice.objects.order_by('-created_at').first()
        next_number = 1 if not last_invoice else int(last_invoice.invoice_number.split('-')[1]) + 1
        validated_data['invoice_number'] = f"INV-{next_number:06d}"
        return super().create(validated_data)


class PaymentSerializer(serializers.ModelSerializer):
    """Serialize payment data."""

    class Meta:
        model = Payment
        fields = [
            'payment_uuid', 'invoice', 'customer', 'payment_amount', 'payment_date',
            'payment_method', 'card_type', 'card_last_four', 'eft_reference', 'check_number',
            'payment_reference', 'is_refund', 'refund_of', 'refund_reason', 'refund_method',
            'notes', 'created_at', 'updated_at'
        ]
        read_only_fields = ['payment_uuid', 'created_at', 'updated_at']

    def validate_payment_amount(self, value):
        if value <= 0:
            raise serializers.ValidationError("Payment amount must be greater than 0")
        return value

    def validate_payment_date(self, value):
        if value > timezone.now().date():
            raise serializers.ValidationError("Payment date cannot be in the future")
        return value

    def create(self, validated_data):
        validated_data['payment_uuid'] = str(uuid.uuid4())
        return super().create(validated_data)


class CustomerCreditSerializer(serializers.ModelSerializer):
    """Serialize customer credit data."""

    class Meta:
        model = CustomerCredit
        fields = [
            'credit_uuid', 'customer', 'credit_amount', 'credit_source', 'source_reference',
            'created_date', 'expiry_date', 'is_expired', 'notes', 'created_at', 'updated_at'
        ]
        read_only_fields = ['credit_uuid', 'created_at', 'updated_at']

    def create(self, validated_data):
        validated_data['credit_uuid'] = str(uuid.uuid4())
        return super().create(validated_data)


class AuditLogSerializer(serializers.ModelSerializer):
    """Serialize audit log data (read-only)."""
    user = UserSerializer(read_only=True)

    class Meta:
        model = AuditLog
        fields = [
            'log_uuid', 'action_type', 'affected_table', 'affected_record_uuid',
            'action_timestamp', 'user', 'action_description', 'change_details_json',
            'reason', 'ip_address', 'device_id'
        ]
        read_only_fields = fields  # Audit logs are immutable


class JobSerializer(serializers.ModelSerializer):
    """Serialize job data with related data."""
    device = DeviceSerializer(read_only=True)
    customer = CustomerSerializer(read_only=True)
    assigned_technician = UserSerializer(read_only=True)
    repairs = RepairSerializer(many=True, read_only=True)

    device_uuid = serializers.CharField(write_only=True)
    customer_uuid = serializers.CharField(write_only=True)
    assigned_technician_id = serializers.IntegerField(write_only=True, required=False)

    class Meta:
        model = Job
        fields = [
            'job_uuid', 'device', 'device_uuid', 'customer', 'customer_uuid',
            'assigned_technician', 'assigned_technician_id', 'job_status', 'intake_date',
            'diagnosis_date', 'completion_date', 'estimated_repair_time', 'actual_repair_time',
            'job_priority', 'is_economical_to_repair', 'warranty_period_days',
            'warranty_expiry_date', 'notes', 'linked_quote', 'linked_invoice', 'repairs',
            'created_at', 'updated_at'
        ]
        read_only_fields = ['job_uuid', 'warranty_expiry_date', 'created_at', 'updated_at', 'repairs']

    def create(self, validated_data):
        validated_data['job_uuid'] = str(uuid.uuid4())

        # Resolve ForeignKey UUIDs
        device_uuid = validated_data.pop('device_uuid')
        customer_uuid = validated_data.pop('customer_uuid')

        device = Device.objects.get(device_uuid=device_uuid)
        customer = Customer.objects.get(customer_uuid=customer_uuid)

        validated_data['device'] = device
        validated_data['customer'] = customer

        if 'assigned_technician_id' in validated_data:
            tech_id = validated_data.pop('assigned_technician_id')
            if tech_id:
                validated_data['assigned_technician_id'] = tech_id

        return super().create(validated_data)
