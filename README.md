
# AMCK Compound – Apartment Management System

## Production Deployment

### Frontend
- Platform: Vercel
- Root Directory: AMCK-Compound/frontend
- Framework: Other
- Build Command: None
- Output Directory: .

### Backend
- Platform: Render
- Runtime: Docker
- Root Directory: AMCK-Compound
- Dockerfile: Dockerfile

### Database
- Database: MySQL
- Import: backend/config/schema.sql

### Environment Variables

Configure these in Render:

AMCK_DB_HOST=your_database_host
AMCK_DB_PORT=3306
AMCK_DB_NAME=amck_compound
AMCK_DB_USER=your_database_user
AMCK_DB_PASS=your_database_password

AMCK_ADMIN_PASSWORD=your_secure_admin_password

AMCK_FRONTEND_ORIGIN=https://your-project.vercel.app

### API
The frontend connects to the Render PHP API.

Update:
frontend/assets/js/config.js

Set API_BASE_URL to:

https://your-render-service.onrender.com/backend/api
