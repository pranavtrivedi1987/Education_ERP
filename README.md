# Education ERP

A standalone, multi-tenant, white-label School & College ERP platform.

## Project goals

- Support multiple customer tenants, institutions, and campuses.
- Provide secure tenant isolation and institution-scoped access control.
- Build modular workflows for admissions, students, academics, attendance, examinations, fees, staff, library, transport, and reporting.
- Use PHP 8.3+, MariaDB 10.11+, and PDO with prepared statements.
- Keep configuration, branding, and institutional data tenant-aware.

## Development status

The repository has been initialized. Database architecture and migration design are the first milestone. SQL migrations are intended for review and local testing before any production deployment.

## Planned structure

```text
database/
  migrations/
  seeds/
docs/
  architecture/
  development/
app/
  (application code will be added after the foundation is approved)
```

## Safety and deployment

- Never commit production credentials, API keys, or personal data.
- Back up databases before applying migrations.
- Review and test migrations against a disposable MariaDB database first.
- Do not run migrations against production without explicit authorization.

## License

License selection is pending. Do not assume this project is open source or grant redistribution rights until a license is chosen.
