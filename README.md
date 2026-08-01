# V4 - Burn Computers Business Management System

Complete business management system for computer repair shops, built with Django + React + TypeScript.

## Project Status

🚀 **Initial Setup Phase** - Backend models and API structure in place

### Completed
- ✅ Django project structure
- ✅ Core models (Customers, Devices, Jobs, Quotes, Invoices, Payments, Credits, Audit Logs)
- ✅ Settings and configuration
- ✅ React + TypeScript frontend setup

### In Progress
- 🔄 Django REST Framework serializers and API endpoints
- 🔄 Frontend React components
- 🔄 Authentication and permissions

### Roadmap
- [ ] Complete core API endpoints (Quote, Invoice, Payment workflows)
- [ ] Build frontend screens (Job Intake, Quote, Invoice, Payment)
- [ ] Testing (unit, integration, E2E)
- [ ] Data migration from V3
- [ ] Production deployment

## Quick Start

### Prerequisites
- Python 3.11+
- Node.js 18+
- pip and npm

### Backend Setup

```bash
cd backend

# Create virtual environment
python -m venv venv
source venv/bin/activate  # On Windows: venv\Scripts\activate

# Install dependencies
pip install -r requirements.txt

# Create .env file
cp .env.example .env

# Run migrations
python manage.py migrate

# Create superuser
python manage.py createsuperuser

# Start development server
python manage.py runserver
```

### Frontend Setup

```bash
cd frontend

# Install dependencies
npm install

# Start development server
npm run dev
```

Frontend will be available at `http://localhost:5173`
Backend API at `http://localhost:8000/api/v1`

## Project Structure

```
v4-app/
├── backend/
│   ├── config/              # Django project settings
│   ├── core/                # Core models
│   ├── api/                 # REST API
│   ├── business/            # Business logic
│   ├── manage.py
│   └── requirements.txt
├── frontend/
│   ├── src/
│   │   ├── components/      # React components
│   │   ├── pages/           # Page components
│   │   ├── hooks/           # Custom hooks
│   │   ├── services/        # API client
│   │   └── App.tsx
│   ├── public/
│   └── package.json
├── .gitignore
└── README.md
```

## Key Features

### Core Modules
- **Customers** - Contact management and relationship tracking
- **Devices** - Device intake, inventory, and repair history
- **Jobs** - Work tracking from intake to completion
- **Quotes** - Repair cost estimation and approval
- **Invoices** - Customer billing and tracking
- **Payments** - Payment recording and reconciliation
- **Checklists** - Device diagnostics and valuation
- **Reports** - Business analytics and reporting

### Advanced Features
- Multi-device sync (offline-first architecture)
- Soft deletes (no permanent data loss)
- Audit trail (complete action history)
- Feature flags (modular, extensible)
- South African compliance (ZAR, VAT, CPA, POPIA)
- Multi-branch support (disabled by default)

## Technology Stack

### Backend
- **Framework:** Django 4.2 + Django REST Framework
- **Database:** SQLite (development), PostgreSQL-ready
- **Language:** Python 3.11+

### Frontend
- **Framework:** React 18 + TypeScript
- **Styling:** Tailwind CSS
- **Components:** shadcn/ui
- **Forms:** React Hook Form + Zod
- **Data fetching:** TanStack Query
- **Routing:** React Router

### Tools
- **Build:** Vite
- **Version Control:** Git
- **API Documentation:** OpenAPI/Swagger (planned)

## Documentation

Detailed specifications are in the separate `V4-Master-Specification` directory:
- `00-V4-Constitution.md` - 18 immutable design laws
- `01-Vision-and-Design-Principles.md` - Design philosophy
- `02-System-Architecture.md` - 25 modules architecture
- `03-Database-Blueprint.md` - Database schema
- `04-Business-Rules.md` - 42 business rules
- `08-API-Specification.md` - REST API spec
- `09-UI-UX-Detailed-Mockups.md` - UI/UX designs

## Development Guidelines

### Code Style
- Follow PEP 8 for Python
- Use TypeScript strict mode
- No unused variables or imports
- Clear, descriptive naming

### Commits
- Write descriptive commit messages
- One logical change per commit
- Reference specifications when relevant

### Testing
- Unit tests for business logic
- Integration tests for API endpoints
- E2E tests for user workflows
- Minimum 80% code coverage

## Environment Variables

See `backend/.env.example` for required environment variables.

## Support

For questions or issues, refer to the V4 Master Specification document.

## License

Internal Use Only - Burn Computers
