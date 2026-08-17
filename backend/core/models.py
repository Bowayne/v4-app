import uuid
from django.db import models
from django.contrib.auth.models import User
from django.utils import timezone
import json


class TimestampedModel(models.Model):
    """Abstract base model with timestamp and soft delete support."""
    created_at = models.DateTimeField(auto_now_add=True)
    updated_at = models.DateTimeField(auto_now=True)
    updated_by = models.ForeignKey(User, null=True, blank=True, on_delete=models.SET_NULL, related_name='%(class)s_updates')
    deleted_at = models.DateTimeField(null=True, blank=True)

    # Multi-device sync fields
    revision = models.IntegerField(default=1)
    origin_device_uuid = models.CharField(max_length=36, null=True, blank=True)

    class Meta:
        abstract = True

    def soft_delete(self):
        """Soft delete by setting deleted_at timestamp."""
        self.deleted_at = timezone.now()
        self.save()

    def restore(self):
        """Restore a soft-deleted record."""
        self.deleted_at = None
        self.save()


class SyncedModel(TimestampedModel):
    """Model with multi-branch support."""
    branch_uuid = models.CharField(max_length=36, null=True, blank=True)

    class Meta:
        abstract = True


class Customer(SyncedModel):
    """Customer contact info and relationship history."""
    customer_uuid = models.CharField(max_length=36, default=uuid.uuid4, unique=True, editable=False, primary_key=True)

    name = models.CharField(max_length=255)
    phone = models.CharField(max_length=20, null=True, blank=True)
    email = models.EmailField(null=True, blank=True)
    address = models.TextField(null=True, blank=True)

    # POPIA compliance
    contact_method_preference = models.CharField(
        max_length=20,
        choices=[('email', 'Email'), ('phone', 'Phone'), ('sms', 'SMS'), ('whatsapp', 'WhatsApp')],
        default='email'
    )
    allow_email_contact = models.BooleanField(default=True)
    allow_sms_contact = models.BooleanField(default=False)
    allow_whatsapp_contact = models.BooleanField(default=False)
    whatsapp_phone = models.CharField(max_length=20, null=True, blank=True)

    # Denormalized fields for fast access
    credit_balance = models.DecimalField(max_digits=10, decimal_places=2, default=0)
    total_spent = models.DecimalField(max_digits=12, decimal_places=2, default=0)
    last_job_date = models.DateField(null=True, blank=True)

    notes = models.TextField(null=True, blank=True)

    class Meta:
        ordering = ['-created_at']
        indexes = [
            models.Index(fields=['name']),
            models.Index(fields=['phone']),
            models.Index(fields=['email']),
            models.Index(fields=['deleted_at']),
        ]

    def __str__(self):
        return self.name


class Device(SyncedModel):
    """Device inventory with repair history."""
    device_uuid = models.CharField(max_length=36, default=uuid.uuid4, unique=True, editable=False, primary_key=True)

    device_type = models.CharField(
        max_length=20,
        choices=[
            ('laptop', 'Laptop'),
            ('desktop', 'Desktop'),
            ('tablet', 'Tablet'),
            ('phone', 'Phone'),
            ('monitor', 'Monitor'),
            ('other', 'Other'),
        ]
    )
    brand = models.CharField(max_length=100)
    model = models.CharField(max_length=200, null=True, blank=True)
    serial_number = models.CharField(max_length=100, null=True, blank=True, unique=True)
    color = models.CharField(max_length=50, null=True, blank=True)

    intake_date = models.DateField(default=timezone.now)
    intake_condition = models.CharField(
        max_length=20,
        choices=[
            ('working', 'Working'),
            ('powers-on', 'Powers On'),
            ('unknown', 'Unknown'),
            ('broken', 'Broken'),
            ('water-damage', 'Water Damage'),
        ],
        null=True, blank=True
    )

    current_owner = models.ForeignKey(Customer, on_delete=models.SET_NULL, null=True, blank=True, related_name='owned_devices')
    original_owner = models.ForeignKey(Customer, on_delete=models.SET_NULL, null=True, blank=True, related_name='originally_owned_devices')

    device_status = models.CharField(
        max_length=20,
        choices=[
            ('in-shop', 'In Shop'),
            ('in-repair', 'In Repair'),
            ('completed', 'Completed'),
            ('waiting-pickup', 'Waiting Pickup'),
            ('sold', 'Sold'),
            ('recycled', 'Recycled'),
            ('lost', 'Lost'),
        ],
        default='in-shop'
    )

    # Specs stored as JSON
    specs_json = models.JSONField(null=True, blank=True)

    # Valuation
    as_is_value = models.DecimalField(max_digits=10, decimal_places=2, null=True, blank=True)
    as_is_value_date = models.DateField(null=True, blank=True)
    as_is_value_method = models.CharField(
        max_length=20,
        choices=[
            ('ai-suggested', 'AI Suggested'),
            ('manual', 'Manual'),
            ('lookup-table', 'Lookup Table'),
            ('historical-avg', 'Historical Average'),
        ],
        null=True, blank=True
    )
    as_is_value_confidence = models.IntegerField(null=True, blank=True)

    after_repair_value = models.DecimalField(max_digits=10, decimal_places=2, null=True, blank=True)
    after_repair_value_date = models.DateField(null=True, blank=True)

    tags = models.JSONField(default=list)
    warranty_expiry = models.DateField(null=True, blank=True)
    notes = models.TextField(null=True, blank=True)

    class Meta:
        ordering = ['-intake_date']
        indexes = [
            models.Index(fields=['serial_number']),
            models.Index(fields=['device_type', 'brand']),
            models.Index(fields=['device_status']),
            models.Index(fields=['warranty_expiry']),
        ]

    def __str__(self):
        return f"{self.brand} {self.model or ''} ({self.device_type})".strip()


class Job(SyncedModel):
    """Work tracking from intake to completion."""
    job_uuid = models.CharField(max_length=36, default=uuid.uuid4, unique=True, editable=False, primary_key=True)

    device = models.ForeignKey(Device, on_delete=models.PROTECT, related_name='jobs')
    customer = models.ForeignKey(Customer, on_delete=models.PROTECT, related_name='jobs')
    assigned_technician = models.ForeignKey(User, on_delete=models.SET_NULL, null=True, blank=True, related_name='jobs_assigned')
    original_technician = models.ForeignKey(User, on_delete=models.SET_NULL, null=True, blank=True, related_name='jobs_created')

    job_status = models.CharField(
        max_length=20,
        choices=[
            ('intake', 'Intake'),
            ('diagnosis', 'Diagnosis'),
            ('quote', 'Quote'),
            ('approved', 'Approved'),
            ('in-progress', 'In Progress'),
            ('completed', 'Completed'),
            ('invoiced', 'Invoiced'),
            ('paid', 'Paid'),
            ('void', 'Void'),
        ],
        default='intake'
    )

    intake_date = models.DateField(default=timezone.now)
    diagnosis_date = models.DateField(null=True, blank=True)
    completion_date = models.DateField(null=True, blank=True)

    estimated_repair_time = models.FloatField(null=True, blank=True)
    actual_repair_time = models.FloatField(null=True, blank=True)

    job_priority = models.CharField(
        max_length=10,
        choices=[('urgent', 'Urgent'), ('normal', 'Normal'), ('low', 'Low')],
        default='normal'
    )

    is_economical_to_repair = models.BooleanField(null=True, blank=True)
    warranty_period_days = models.IntegerField(default=30)
    warranty_expiry_date = models.DateField(null=True, blank=True)

    notes = models.TextField(null=True, blank=True)

    linked_quote = models.OneToOneField('Quote', on_delete=models.SET_NULL, null=True, blank=True, related_name='linked_job')
    linked_invoice = models.OneToOneField('Invoice', on_delete=models.SET_NULL, null=True, blank=True, related_name='linked_job')

    class Meta:
        ordering = ['-intake_date']
        indexes = [
            models.Index(fields=['job_status']),
            models.Index(fields=['assigned_technician']),
            models.Index(fields=['device']),
            models.Index(fields=['customer']),
        ]

    def __str__(self):
        return f"Job {self.job_uuid[:8]}... - {self.device}"


class Repair(SyncedModel):
    """Individual faults and repairs."""
    repair_uuid = models.CharField(max_length=36, default=uuid.uuid4, unique=True, editable=False, primary_key=True)

    job = models.ForeignKey(Job, on_delete=models.CASCADE, related_name='repairs')

    fault_category = models.CharField(
        max_length=20,
        choices=[
            ('screen', 'Screen'),
            ('battery', 'Battery'),
            ('keyboard', 'Keyboard'),
            ('port', 'Port'),
            ('wifi', 'WiFi'),
            ('audio', 'Audio'),
            ('storage', 'Storage'),
            ('ram', 'RAM'),
            ('cpu', 'CPU'),
            ('other', 'Other'),
        ],
        null=True, blank=True
    )

    fault_description = models.TextField()
    fault_severity = models.CharField(
        max_length=10,
        choices=[('critical', 'Critical'), ('high', 'High'), ('medium', 'Medium'), ('low', 'Low')],
        default='medium'
    )

    repair_status = models.CharField(
        max_length=20,
        choices=[
            ('identified', 'Identified'),
            ('approved', 'Approved'),
            ('completed', 'Completed'),
            ('cannot-fix', 'Cannot Fix'),
        ],
        default='identified'
    )

    estimated_cost = models.DecimalField(max_digits=10, decimal_places=2, null=True, blank=True)
    actual_cost = models.DecimalField(max_digits=10, decimal_places=2, null=True, blank=True)
    estimated_time = models.FloatField(null=True, blank=True)
    actual_time = models.FloatField(null=True, blank=True)

    parts_used = models.JSONField(null=True, blank=True)
    is_warrantied = models.BooleanField(default=True)
    labor_cost = models.DecimalField(max_digits=10, decimal_places=2, default=0)
    notes = models.TextField(null=True, blank=True)

    class Meta:
        ordering = ['created_at']
        indexes = [
            models.Index(fields=['job']),
            models.Index(fields=['repair_status']),
        ]

    def __str__(self):
        return f"{self.fault_description}"


class Quote(SyncedModel):
    """Repair cost estimates."""
    quote_uuid = models.CharField(max_length=36, default=uuid.uuid4, unique=True, editable=False, primary_key=True)

    quote_number = models.CharField(max_length=50, unique=True)
    job = models.ForeignKey(Job, on_delete=models.PROTECT, related_name='quotes')
    customer = models.ForeignKey(Customer, on_delete=models.PROTECT, related_name='quotes')

    quote_date = models.DateField(default=timezone.now)
    valid_until_date = models.DateField()

    quote_status = models.CharField(
        max_length=20,
        choices=[
            ('draft', 'Draft'),
            ('sent', 'Sent'),
            ('approved', 'Approved'),
            ('declined', 'Declined'),
            ('superseded', 'Superseded'),
        ],
        default='draft'
    )

    line_items_json = models.JSONField(default=list)
    subtotal_before_discount = models.DecimalField(max_digits=10, decimal_places=2)
    discount_type = models.CharField(max_length=20, choices=[('percentage', 'Percentage'), ('fixed', 'Fixed')], null=True, blank=True)
    discount_amount = models.DecimalField(max_digits=10, decimal_places=2, default=0)
    discount_reason = models.TextField(null=True, blank=True)

    subtotal_after_discount = models.DecimalField(max_digits=10, decimal_places=2)
    vat_enabled = models.BooleanField(default=False)
    vat_rate = models.DecimalField(max_digits=5, decimal_places=2, default=0.15)
    tax_amount = models.DecimalField(max_digits=10, decimal_places=2, default=0)
    quote_total = models.DecimalField(max_digits=10, decimal_places=2)

    approved_by_customer_email = models.EmailField(null=True, blank=True)
    approved_by_manager = models.ForeignKey(User, on_delete=models.SET_NULL, null=True, blank=True, related_name='quotes_approved')
    approval_timestamp = models.DateTimeField(null=True, blank=True)
    approval_method = models.CharField(max_length=20, null=True, blank=True)

    class Meta:
        ordering = ['-quote_date']
        indexes = [
            models.Index(fields=['quote_number']),
            models.Index(fields=['quote_status']),
            models.Index(fields=['customer']),
        ]

    def __str__(self):
        return f"Quote {self.quote_number}"


class Invoice(SyncedModel):
    """Customer billing."""
    invoice_uuid = models.CharField(max_length=36, default=uuid.uuid4, unique=True, editable=False, primary_key=True)

    invoice_number = models.CharField(max_length=50, unique=True)
    job = models.ForeignKey(Job, on_delete=models.PROTECT, related_name='invoices')
    customer = models.ForeignKey(Customer, on_delete=models.PROTECT, related_name='invoices')
    quote = models.ForeignKey(Quote, on_delete=models.SET_NULL, null=True, blank=True, related_name='invoices')

    invoice_date = models.DateField(default=timezone.now)
    due_date = models.DateField()

    invoice_status = models.CharField(
        max_length=20,
        choices=[
            ('draft', 'Draft'),
            ('sent', 'Sent'),
            ('pending', 'Pending'),
            ('paid', 'Paid'),
            ('partial', 'Partial'),
            ('void', 'Void'),
            ('overdue', 'Overdue'),
        ],
        default='draft'
    )

    line_items_json = models.JSONField(default=list)
    subtotal_before_discount = models.DecimalField(max_digits=10, decimal_places=2)
    discount_type = models.CharField(max_length=20, choices=[('percentage', 'Percentage'), ('fixed', 'Fixed')], null=True, blank=True)
    discount_amount = models.DecimalField(max_digits=10, decimal_places=2, default=0)
    discount_reason = models.TextField(null=True, blank=True)

    subtotal_after_discount = models.DecimalField(max_digits=10, decimal_places=2)
    vat_enabled = models.BooleanField(default=False)
    vat_rate = models.DecimalField(max_digits=5, decimal_places=2, default=0.15)
    tax_amount = models.DecimalField(max_digits=10, decimal_places=2, default=0)
    invoice_total = models.DecimalField(max_digits=10, decimal_places=2)

    amount_paid = models.DecimalField(max_digits=10, decimal_places=2, default=0)
    amount_remaining = models.DecimalField(max_digits=10, decimal_places=2)

    payment_terms = models.CharField(max_length=50, null=True, blank=True)
    payment_method_received = models.CharField(max_length=20, null=True, blank=True)

    sent_to_customer_email = models.EmailField(null=True, blank=True)
    sent_timestamp = models.DateTimeField(null=True, blank=True)

    class Meta:
        ordering = ['-invoice_date']
        indexes = [
            models.Index(fields=['invoice_number']),
            models.Index(fields=['invoice_status']),
            models.Index(fields=['customer']),
            models.Index(fields=['due_date']),
            models.Index(fields=['amount_remaining']),
        ]

    def __str__(self):
        return f"Invoice {self.invoice_number}"


class Payment(TimestampedModel):
    """Payment records."""
    payment_uuid = models.CharField(max_length=36, default=uuid.uuid4, unique=True, editable=False, primary_key=True)

    invoice = models.ForeignKey(Invoice, on_delete=models.PROTECT, related_name='payments')
    customer = models.ForeignKey(Customer, on_delete=models.PROTECT, related_name='payments')

    payment_amount = models.DecimalField(max_digits=10, decimal_places=2)
    payment_date = models.DateField()
    payment_method = models.CharField(
        max_length=20,
        choices=[
            ('cash', 'Cash'),
            ('credit-card', 'Credit Card'),
            ('debit-card', 'Debit Card'),
            ('eft', 'EFT'),
            ('check', 'Check'),
            ('credit-note', 'Credit Note'),
            ('gift-card', 'Gift Card'),
            ('other', 'Other'),
        ]
    )

    card_type = models.CharField(max_length=20, null=True, blank=True)
    card_last_four = models.CharField(max_length=4, null=True, blank=True)
    eft_reference = models.CharField(max_length=50, null=True, blank=True)
    check_number = models.CharField(max_length=20, null=True, blank=True)
    payment_reference = models.CharField(max_length=100, null=True, blank=True)

    is_refund = models.BooleanField(default=False)
    refund_of = models.ForeignKey('self', on_delete=models.SET_NULL, null=True, blank=True, related_name='refunds')
    refund_reason = models.TextField(null=True, blank=True)
    refund_method = models.CharField(max_length=20, null=True, blank=True)

    notes = models.TextField(null=True, blank=True)

    class Meta:
        ordering = ['-payment_date']
        indexes = [
            models.Index(fields=['invoice']),
            models.Index(fields=['customer']),
            models.Index(fields=['payment_date']),
            models.Index(fields=['payment_method']),
        ]

    def __str__(self):
        return f"Payment {self.payment_uuid[:8]}... - {self.payment_amount}"


class CustomerCredit(SyncedModel):
    """Customer account balance from overpayments."""
    credit_uuid = models.CharField(max_length=36, default=uuid.uuid4, unique=True, editable=False, primary_key=True)

    customer = models.OneToOneField(Customer, on_delete=models.CASCADE, related_name='credit')

    credit_amount = models.DecimalField(max_digits=10, decimal_places=2)
    credit_source = models.CharField(
        max_length=20,
        choices=[
            ('overpayment', 'Overpayment'),
            ('deposit', 'Deposit'),
            ('loyalty', 'Loyalty'),
            ('manager-adjustment', 'Manager Adjustment'),
            ('refund', 'Refund'),
        ]
    )

    source_reference = models.CharField(max_length=100, null=True, blank=True)
    created_date = models.DateField(default=timezone.now)
    expiry_date = models.DateField(null=True, blank=True)
    is_expired = models.BooleanField(default=False)

    notes = models.TextField(null=True, blank=True)

    class Meta:
        indexes = [
            models.Index(fields=['customer']),
            models.Index(fields=['expiry_date']),
        ]

    def __str__(self):
        return f"Credit {self.customer.name} - {self.credit_amount}"


class AuditLog(models.Model):
    """Immutable audit trail."""
    log_uuid = models.CharField(max_length=36, default=uuid.uuid4, unique=True, editable=False, primary_key=True)

    action_type = models.CharField(max_length=50)
    affected_table = models.CharField(max_length=50)
    affected_record_uuid = models.CharField(max_length=36)

    action_timestamp = models.DateTimeField(default=timezone.now)
    user = models.ForeignKey(User, on_delete=models.SET_NULL, null=True, blank=True, related_name='audit_logs')

    action_description = models.TextField()
    change_details_json = models.JSONField(null=True, blank=True)
    reason = models.TextField(null=True, blank=True)

    ip_address = models.GenericIPAddressField(null=True, blank=True)
    device_id = models.CharField(max_length=100, null=True, blank=True)

    class Meta:
        ordering = ['-action_timestamp']
        indexes = [
            models.Index(fields=['affected_table', 'affected_record_uuid']),
            models.Index(fields=['action_timestamp']),
            models.Index(fields=['user']),
            models.Index(fields=['action_type']),
        ]

    def __str__(self):
        return f"{self.action_type} - {self.affected_table} at {self.action_timestamp}"
