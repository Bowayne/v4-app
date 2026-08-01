from django.urls import path, include
from rest_framework.routers import DefaultRouter
from . import views

router = DefaultRouter()
router.register(r'customers', views.CustomerViewSet, basename='customer')
router.register(r'devices', views.DeviceViewSet, basename='device')
router.register(r'jobs', views.JobViewSet, basename='job')
router.register(r'quotes', views.QuoteViewSet, basename='quote')
router.register(r'invoices', views.InvoiceViewSet, basename='invoice')
router.register(r'payments', views.PaymentViewSet, basename='payment')

urlpatterns = [
    path('', include(router.urls)),
]
