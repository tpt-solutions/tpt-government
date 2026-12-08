# TPT Government Platform

[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](https://opensource.org/licenses/MIT)
[![Docker](https://img.shields.io/badge/Docker-Ready-blue)](https://docker.com)
[![PHP 8.1+](https://img.shields.io/badge/PHP-8.1+-777BB4)](https://php.net)
[![MySQL 8.0](https://img.shields.io/badge/MySQL-8.0-4479A1)](https://mysql.com)

A comprehensive, open-source government platform with AI integration, PWA capabilities, and enterprise-grade security. Built for modern government agencies that need robust, scalable, and user-friendly digital services.

## 🚀 Quick Start (5 Minutes)

### Option 1: One-Click Docker Deployment (Recommended)

```bash
# 1. Clone the repository
git clone https://github.com/PhillipC05/tpt-government.git
cd tpt-government

# 2. Start the platform
export GRAFANA_ADMIN_PASSWORD="<choose a strong password>"
./deploy.sh deploy

# 3. Open your browser
# Main Application: http://localhost
# Admin Panel: http://localhost/admin
```

That's it! The platform will be running with all services configured automatically.

### Option 2: Manual Setup

```bash
# Install PHP and JavaScript dependencies
composer install
npm install

# Copy environment configuration, then set the DB_* values in .env
cp .env.example .env

# Create the database schema
php src/php/migrations/migrate.php

# Start the development server (from the project root; PHP 8.2+)
php -S localhost:8000 -t public public/index.php
```

With `APP_ENV=local` and no database configured, a demo admin login is available: `admin@gov.local` / `password`. This login is disabled in every other environment.

To create a real administrator on a migrated database, set the password in the environment (never on the command line) and run:

```bash
TPT_PASSWORD='use-a-long-passphrase' php bin/tpt user:create --email=ops@agency.example --name="Ops Admin" --role=admin
```

Passwords must be at least 12 characters. `--password-stdin` reads the password from standard input instead. Other `bin/tpt` commands are not implemented yet.

## 📋 What Makes TPT Special

### 🎯 **Built for Government Agencies**
- **Compliance-Oriented**: Audit logs, data retention and GDPR-related features. Certification is the responsibility of the operating agency.
- **Multi-Tenant**: Support multiple government departments
- **Audit Trails**: Complete logging for compliance and transparency
- **Accessibility**: Built with WCAG 2.1 AA as the target. Automated checks exist; the platform has not been independently audited.

### 🤖 **AI-Powered Features**
- **Document Analysis**: Automatic processing of government forms
- **Smart Classification**: AI-powered content categorization
- **Automated Workflows**: Intelligent task routing and approval
- **Chat Support**: AI assistants for citizen services

### 🔧 **Developer-Friendly**
- **Modular Architecture**: Easy to extend and customize
- **RESTful APIs**: Well-documented API endpoints
- **Plugin System**: Add custom functionality without core changes
- **Modern Tech Stack**: PHP 8.2, vanilla JavaScript PWA, MySQL 8.0, Redis (optional)

### 📱 **Citizen-Centric Design**
- **Progressive Web App**: Works offline and on mobile
- **Multi-Language**: Support for 50+ languages
- **Accessibility**: Screen reader compatible and keyboard navigable
- **Mobile-First**: Responsive design for all devices

## 🏗️ Architecture Overview

```
┌─────────────────┐    ┌─────────────────┐    ┌─────────────────┐
│   Web Frontend  │    │   API Gateway   │    │  Admin Portal   │
│ (Vanilla JS PWA)│◄──►│   (Nginx)       │◄──►│  (PHP pages)    │
└─────────────────┘    └─────────────────┘    └─────────────────┘
         │                        │                        │
         └────────────────────────┼────────────────────────┘
                                  │
                    ┌─────────────────┐
                    │   Core Services │
                    │   (PHP 8.2)     │
                    └─────────────────┘
                             │
          ┌──────────────────┼──────────────────┐
          │                  │                  │
┌─────────────────┐ ┌─────────────────┐ ┌─────────────────┐
│   Database      │ │   Cache         │ │   Queue         │
│   (MySQL 8.0)   │ │   (Redis)       │ │   (Redis)       │
└─────────────────┘ └─────────────────┘ └─────────────────┘
```

## 📦 Core Features

### 🔐 **Authentication & Security**
- **Multi-Factor Authentication**: Email, SMS, TOTP, WebAuthn/Passkeys
- **OAuth 2.0 & OpenID Connect**: Integration with government identity providers
- **Role-Based Access Control**: Granular permissions system
- **Security Headers**: OWASP recommended protections
- **Rate Limiting**: DDoS protection and abuse prevention

### 📄 **Document Management**
- **Open Document Support**: ODT, ODS, ODP formats
- **AI-Powered Processing**: Automatic form recognition and data extraction
- **Version Control**: Complete document history and collaboration
- **Digital Signatures**: Legally binding electronic signatures
- **Compliance Storage**: Government-grade document retention

### 🔄 **Workflow Automation**
- **Visual Workflow Designer**: Drag-and-drop process creation
- **Conditional Logic**: Smart routing based on data and rules
- **Approval Chains**: Multi-level review and approval processes
- **Integration APIs**: Connect with existing government systems
- **Real-Time Monitoring**: Live workflow status and analytics

### 🌐 **ERP Integration**
- **SAP Integration**: Certified SAP connector
- **Oracle E-Business**: Full EBS compatibility
- **Microsoft Dynamics**: Native Dynamics integration
- **Workday HCM**: Modern HCM system integration
- **Generic Connectors**: Custom ERP system support

### 📊 **Reporting & Analytics**
- **Real-Time Dashboards**: Live data visualization
- **Custom Reports**: Drag-and-drop report builder
- **Data Export**: Multiple formats (PDF, Excel, CSV)
- **Scheduled Reports**: Automated report generation
- **API Access**: Programmatic data access

### 📱 **Progressive Web App**
- **Offline Capability**: Works without internet connection
- **Push Notifications**: Real-time updates and alerts
- **Mobile Optimization**: Native app-like experience
- **Background Sync**: Automatic data synchronization
- **Installable**: Add to home screen on mobile devices

## 🚀 Deployment Options

### 🌊 **Digital Ocean**
```bash
# Follow the guide: docs/deployment/digital-ocean.md

git clone https://github.com/PhillipC05/tpt-government.git
cd tpt-government
export GRAFANA_ADMIN_PASSWORD="<choose a strong password>"
./deploy.sh deploy
```

Hosting providers publish their own compliance certifications and pricing. Check those directly before choosing a provider; this project does not certify them.

### 🐳 **Docker (Simplest)**
```bash
# Single command deployment
export GRAFANA_ADMIN_PASSWORD="<choose a strong password>"
./deploy.sh deploy

# Production with SSL
docker-compose -f docker-compose.prod.yml up -d
```

### ☸️ **Kubernetes (Enterprise)**
```bash
# Full Kubernetes deployment
kubectl apply -f k8s/

# With auto-scaling
kubectl apply -f k8s/hpa.yaml
```

### 🏢 **Traditional Hosting**
```bash
# Manual installation (see Option 2 in Quick Start)
composer install
cp .env.example .env   # then edit .env
php src/php/migrations/migrate.php
# Point the web server's document root at public/ (public/.htaccess routes requests)
```

### ☁️ **Major Cloud Providers (Detailed Guides)**

#### **Enterprise & Government-Grade**
- **[AWS (Amazon Web Services)](docs/deployment/aws.md)** - FedRAMP High, 25+ regions, enterprise features
- **[Azure (Microsoft)](docs/deployment/azure.md)** - GCC High, Active Directory integration, 60+ regions
- **[Google Cloud Platform](docs/deployment/google-cloud.md)** - AI/ML focus, Vertex AI, 35+ regions

#### **Cost-Effective Alternatives**
- **[Digital Ocean](docs/deployment/digital-ocean.md)** - FedRAMP Moderate, simple interface, $12/month
- **[Linode (Akamai)](docs/deployment/linode.md)** - SOC 2 certified, 11 regions, $5/month
- **[Vultr](docs/deployment/vultr.md)** - SOC 2 certified, 32 regions, $6/month
- **[Hetzner](docs/deployment/hetzner.md)** - ISO 27001 certified, Europe focus, €3/month

#### **Asia-Pacific Providers**
- **[Alibaba Cloud](docs/deployment/alibaba-cloud.md)** - MLPS certified, China + international, competitive pricing
- **[Tencent Cloud](docs/deployment/tencent-cloud.md)** - Trusted Cloud certified, global coverage, cost-effective

### 🏢 **Traditional Hosting**
- **On-Premises**: Use Docker or manual installation
- **Hybrid Cloud**: Combine cloud and on-premises infrastructure

## 📚 Documentation

### For Users and Administrators
- **[Getting Started](docs/getting-started.md)**: Setup and first steps
- **[Quick Start for Admins](docs/admin/quick-start.md)**: Admin essentials
- **[FAQ](docs/faq.md)**: Frequently asked questions

### For Developers
- **[API Documentation](docs/api/README.md)**: API reference
- **[Deployment guides](docs/deployment/README.md)**: Cloud and container deployment

Planned guides (user manual, security guide, plugin development, contributing) are tracked in [todo.md](todo.md).

## 🔧 System Requirements

### Minimum Requirements
- **CPU**: 1 GHz dual-core processor
- **RAM**: 2 GB
- **Storage**: 20 GB available space
- **Network**: 10 Mbps internet connection

### Recommended Requirements
- **CPU**: 2 GHz quad-core processor
- **RAM**: 8 GB
- **Storage**: 100 GB SSD
- **Network**: 100 Mbps internet connection

### Supported Platforms
- **Operating Systems**: Linux, Windows, macOS
- **Web Servers**: Nginx, Apache
- **Databases**: MySQL 8.0+, PostgreSQL 13+
- **Cache**: Redis 6.0+
- **PHP**: 8.2 or higher

## 🔒 Security Features

Status key: ✅ verified by a check in this repository (noted in brackets) · 🚧 planned or not yet verified. Items marked 🚧 are not guaranteed by the current code.

### Authentication
- ✅ Password login with password hashing and session regeneration on login
- ✅ CSRF protection on login and logout (GET /api/csrf)
- ✅ Login rate limiting, client IP read from trusted proxies only
- 🚧 Multi-Factor Authentication (MFA): code exists in src/php/core/MultiFactorAuth.php, not tested
- 🚧 OAuth 2.0 & OpenID Connect: code exists in src/php/core/OAuthManager.php, not tested
- 🚧 Passwordless authentication
- 🚧 Biometric support (WebAuthn)

### Authorization
- ✅ Role-based access: `auth` and `admin` route middleware (anonymous → 302/401, citizen → 403 on /admin)
- 🚧 Attribute-based access control (ABAC)
- 🚧 Fine-grained permissions
- ✅ Session management: HttpOnly, SameSite=Strict cookies; Secure when served over HTTPS

### Data Protection
- ✅ Password hashes are never returned by the API
- 🚧 Encryption at rest (EncryptionManager exists, not verified)
- 🚧 Secure key management
- 🚧 GDPR compliance tooling (not verified; audit-log and retention code exists but is untested)

### Network Security
- ✅ Security headers from the app: X-Content-Type-Options, X-Frame-Options, Referrer-Policy, X-XSS-Protection
- ✅ CORS limited to origins in CORS_ALLOWED_ORIGINS (same-origin only when unset)
- ✅ Rate limiting on login (not a DDoS defence; use your edge or load balancer for that)
- 🚧 Content-Security-Policy and HSTS: set in k8s/ingress.yaml and `nginx/`, not verified end-to-end
- 🚧 TLS termination and certificates: depend on your deployment
- 🚧 Network segmentation

## 📈 Performance

### Benchmarks
Not yet measured for this release. Previous figures in this README had no supporting test, so they were removed. Benchmark tooling is in `artillery.yml` and `benchmarks/`; published results are tracked in [todo.md](todo.md). `artillery.yml` logs in as a test account, so set `LOAD_TEST_PASSWORD` to that account's password first. Run it only against a disposable instance.

### Optimization Features
- ✅ Redis Caching
- ✅ Database Query Optimization
- ✅ CDN Integration
- ✅ Lazy Loading
- ✅ Image Optimization

### Sending notifications by email

Modules record notifications in the `notification_outbox` table as `pending`. Nothing is sent until a delivery run is configured. Run it on a schedule (for example, cron every few minutes):

```bash
MAIL_HOST=smtp.example.org MAIL_PORT=587 MAIL_FROM=noreply@example.org \
MAIL_USERNAME=... MAIL_PASSWORD=... php scripts/deliver-notifications.php 50
```

Without `MAIL_HOST`, the command sends nothing and reports how many rows are pending. Credentials are sent only after STARTTLS, which is on by default. Each row is retried up to `MAIL_MAX_ATTEMPTS` times (default 5). A traffic ticket is emailed only when it is created with an `owner_email`. Other rows with no user or address stay pending.

## 🌍 Internationalization

### Supported Languages
- English (en)
- Spanish (es)
- French (fr)
- German (de)
- Chinese (zh)
- Arabic (ar)
- And 45+ more languages

### RTL Support
- ✅ Arabic, Hebrew, Persian
- ✅ Proper text direction
- ✅ RTL-aware layouts

### Localization Features
- ✅ Date/Time formatting
- ✅ Number formatting
- ✅ Currency display
- ✅ Cultural adaptations

## 🤝 Contributing

We welcome contributions from the community! Please see our [Contributing Guide](docs/dev/contributing.md) for details.

### Development Setup
```bash
# Clone repository
git clone https://github.com/PhillipC05/tpt-government.git
cd tpt-government

# Install dependencies
composer install
npm install

# Setup development environment
cp .env.example .env
php src/php/migrations/migrate.php

# Start development servers
npm run dev                                    # front-end on http://localhost:3000
php -S localhost:8000 -t public public/index.php   # application
```

### Testing
```bash
# PHP
composer test
composer test:unit
composer test:integration

# JavaScript
npm test
npm run lint

# End-to-end (Cypress, needs a running app)
npm run test:e2e
```

Current status of the test suites is tracked in [todo.md](todo.md) (P2 "Tests").

## ⚠️ Known Limitations

This is a pre-release codebase. Before relying on it in production, read [todo.md](todo.md). The main open items are:

- Most of the 62 department modules are not yet connected to HTTP routes.
- The PHP and JavaScript test suites do not yet pass.
- Feature claims in the sections above (for example the security feature list) are being verified; treat any item without a test or doc as unconfirmed.

## 📄 License

This project is licensed under the MIT License - see the [LICENSE](LICENSE) file for details.

## 🆘 Support

### Community Support
- **Issues**: [GitHub Issues](https://github.com/PhillipC05/tpt-government/issues)

## 🙏 Acknowledgments

- **Open Source Community**: For the amazing tools and libraries
- **Government Partners**: For requirements and feedback
- **Contributors**: For their time and expertise
- **Users**: For adopting and improving the platform

## 📞 Contact

- **Website**: [government.tptsolutions.co.nz](https://government.tptsolutions.co.nz)

---

**Ready to transform your government services?** 🚀

[Get Started Now](docs/getting-started.md)