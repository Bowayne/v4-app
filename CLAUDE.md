# BurnSpecV4 - Workspace Configuration

## Project Overview
**BurnSpecV4** is the next-generation business management system for Burn Computers (computer repair shop). Built with Django + React + TypeScript, it replaces the legacy V3 system.

**Status:** Initial Setup Phase - Backend models and API structure in place
**Deploy Target:** www.burncomputers.co.za (production-only, no local dev)
**Tech Stack:** Django 4.2 + React 18 + TypeScript 5 + Tailwind CSS

## Workspace Setup

### Default Working Directory
This directory: `C:\Users\Burn_Computers\OneDrive\ai\projects\v4-app`

### Environment
- **Backend:** Python 3.11+ with Django
  - Location: `./backend`
  - Database: SQLite (dev), PostgreSQL (prod)
  - API: Django REST Framework at `/api/v1`

- **Frontend:** Node.js 18+ with React/TypeScript
  - Location: `./frontend`
  - Framework: React 18 + Vite
  - Styling: Tailwind CSS + shadcn/ui
  - Dev server: `http://localhost:5173`

### Quick Commands
```bash
# Backend setup
cd backend
python -m venv venv
venv\Scripts\activate  # Windows
pip install -r requirements.txt
python manage.py migrate
python manage.py runserver

# Frontend setup
cd frontend
npm install
npm run dev

# Deployment (production)
# See DEPLOY.sh, deploy.py, deploy.ps1, or V4_DEPLOYMENT_GUIDE.md
```

## Project Structure
```
v4-app/
├── backend/              # Django app (core, api, business, config)
├── frontend/             # React + TypeScript (src, dist, public)
├── backend-php/          # Legacy PHP backend (for reference)
├── V4-Master-Specification/  # Spec docs (separate location)
├── .github/              # GitHub Actions CI/CD
├── DEPLOY*.md            # Deployment guides
└── deploy.*              # Deployment scripts (py/sh/ps1)
```

## Key Documentation
- **V4-Master-Specification/** (separate folder):
  - `00-V4-Constitution.md` - 18 immutable design laws
  - `01-Vision-and-Design-Principles.md` - Design philosophy
  - `02-System-Architecture.md` - 25 modules architecture
  - `03-Database-Blueprint.md` - Schema and structure
  - `04-Business-Rules.md` - 42 business rules
  - `08-API-Specification.md` - REST API spec
  - `09-UI-UX-Detailed-Mockups.md` - UI/UX designs

- **This directory:**
  - `README.md` - Project overview
  - `V4_DEPLOYMENT_GUIDE.md` - Deployment walkthrough
  - `V4_REBUILD_PLAN.md` - Current rebuild strategy

## Important Constraints

### Production Deployment Only
- All V4 work targets **www.burncomputers.co.za** as production
- No local dev servers or staging instances
- Database must be PostgreSQL (not SQLite)
- SSL/HTTPS required
- Environment variables must never contain hardcoded secrets

### Related Systems
- **Burn Portal V3** (`../Burn_Portal_v3/`) - Current live system
- **BurnMacSpec V3** (`../burnmacspecV3/`) - Hardware diagnostics script
- **Staff Portal** (`deployment/staff-portal-v3/`) - Online portal (separate codebase at burncomputers.co.za)

### Data Safety
- Never delete/modify `backend/db.sqlite3` or production PostgreSQL without explicit confirmation
- Always take backups before data modifications
- Soft deletes required (no permanent data loss)

## Git Status
- Repository: Active with recent commits
- Branch: master
- Uncommitted changes tracked (see `git status`)
- Deployment scripts regularly added

## Development Approach
1. Follow the V4 Constitution (immutable design laws)
2. Refer to Master Specification for context before changes
3. One logical change per commit
4. Keep deployment scripts up-to-date
5. Test locally before attempting production deployment

## Deployment Options
Multiple deployment methods available:
- `deploy.sh` - Bash/Linux deployment
- `deploy.py` - Python-based deployment (FTP, shell access)
- `deploy.ps1` - PowerShell deployment
- `DEPLOY.bat` - Windows batch
- GitHub Actions - Automated CI/CD pipeline

Choose based on available server access (FTP, SSH, cPanel, etc.).

---
**Workspace Owner:** bowayne@gmail.com  
**Last Updated:** 2026-08-02
