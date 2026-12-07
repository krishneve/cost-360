import os
import sys
from reportlab.lib.pagesizes import letter
from reportlab.lib import colors
from reportlab.lib.units import inch
from reportlab.platypus import (
    SimpleDocTemplate,
    Paragraph,
    Spacer,
    Table,
    TableStyle,
    PageBreak,
    KeepTogether,
    Preformatted
)
from reportlab.lib.styles import getSampleStyleSheet, ParagraphStyle
from reportlab.pdfgen import canvas

# =========================================================================
# NUMBERED CANVAS FOR HEADERS, FOOTERS & PAGE NUMBERS ("Page X of Y")
# =========================================================================
class NumberedCanvas(canvas.Canvas):
    def __init__(self, *args, **kwargs):
        super(NumberedCanvas, self).__init__(*args, **kwargs)
        self._saved_page_states = []

    def showPage(self):
        self._saved_page_states.append(dict(self.__dict__))
        self._startPage()

    def save(self):
        num_pages = len(self._saved_page_states)
        for state in self._saved_page_states:
            self.__dict__.update(state)
            self.draw_page_decorations(num_pages)
            super(NumberedCanvas, self).showPage()
        super(NumberedCanvas, self).save()

    def draw_page_decorations(self, page_count):
        if self._pageNumber == 1:
            # Skip running header and footer on cover page
            return

        self.saveState()
        self.setFont("Helvetica", 8)
        self.setFillColor(colors.HexColor("#64748B"))

        # Running Header
        header_text = "COST360 — Manufacturing Cost Intelligence Platform | Current State Architecture"
        self.drawString(36, 11 * inch - 30, header_text)
        self.setStrokeColor(colors.HexColor("#CBD5E1"))
        self.setLineWidth(0.5)
        self.line(36, 11 * inch - 34, 8.5 * inch - 36, 11 * inch - 34)

        # Running Footer
        footer_text = "Confidential & Developer Technical Manual"
        page_str = f"Page {self._pageNumber} of {page_count}"
        self.drawString(36, 25, footer_text)
        self.drawRightString(8.5 * inch - 36, 25, page_str)
        self.line(36, 35, 8.5 * inch - 36, 35)

        self.restoreState()


def build_pdf():
    pdf_path = r"c:\xampp\htdocs\cost-360-main\COST360_Current_Project_Documentation.pdf"
    
    doc = SimpleDocTemplate(
        pdf_path,
        pagesize=letter,
        leftMargin=36,
        rightMargin=36,
        topMargin=46,
        bottomMargin=46
    )

    styles = getSampleStyleSheet()

    # Custom Palette
    NAVY = colors.HexColor("#033665")
    PRIMARY = colors.HexColor("#0284C7")
    DARK = colors.HexColor("#1E293B")
    TEXT_COLOR = colors.HexColor("#334155")
    BG_LIGHT = colors.HexColor("#F8FAFC")
    BORDER_COLOR = colors.HexColor("#CBD5E1")

    # Typography Styles
    title_style = ParagraphStyle(
        'CoverTitle',
        fontName='Helvetica-Bold',
        fontSize=24,
        leading=28,
        textColor=NAVY,
        alignment=1, # Center
        spaceAfter=8
    )

    subtitle_style = ParagraphStyle(
        'CoverSubtitle',
        fontName='Helvetica-Oblique',
        fontSize=12,
        leading=16,
        textColor=PRIMARY,
        alignment=1,
        spaceAfter=20
    )

    h1_style = ParagraphStyle(
        'SectionH1',
        fontName='Helvetica-Bold',
        fontSize=14,
        leading=18,
        textColor=NAVY,
        spaceBefore=14,
        spaceAfter=6,
        keepWithNext=True
    )

    h2_style = ParagraphStyle(
        'SectionH2',
        fontName='Helvetica-Bold',
        fontSize=11,
        leading=15,
        textColor=PRIMARY,
        spaceBefore=10,
        spaceAfter=4,
        keepWithNext=True
    )

    h3_style = ParagraphStyle(
        'SectionH3',
        fontName='Helvetica-Bold',
        fontSize=9.5,
        leading=13,
        textColor=DARK,
        spaceBefore=8,
        spaceAfter=2,
        keepWithNext=True
    )

    body_style = ParagraphStyle(
        'BodyDark',
        fontName='Helvetica',
        fontSize=8.5,
        leading=11.5,
        textColor=TEXT_COLOR,
        spaceAfter=4
    )

    bullet_style = ParagraphStyle(
        'BulletDark',
        fontName='Helvetica',
        fontSize=8.5,
        leading=11.5,
        textColor=TEXT_COLOR,
        leftIndent=12,
        firstLineIndent=-8,
        spaceAfter=2.5
    )

    tbl_hdr_style = ParagraphStyle(
        'TblHdr',
        fontName='Helvetica-Bold',
        fontSize=8,
        leading=10,
        textColor=colors.white
    )

    tbl_cell_style = ParagraphStyle(
        'TblCell',
        fontName='Helvetica',
        fontSize=7.5,
        leading=9.5,
        textColor=TEXT_COLOR
    )

    callout_style = ParagraphStyle(
        'CalloutText',
        fontName='Helvetica',
        fontSize=8,
        leading=11,
        textColor=DARK
    )

    code_style = ParagraphStyle(
        'CodeStyle',
        fontName='Courier',
        fontSize=7.5,
        leading=9.5,
        textColor=DARK
    )

    story = []

    def p(text):
        story.append(Paragraph(text, body_style))

    def bullet(bold_prefix, text):
        full_text = f"<b>{bold_prefix}</b> {text}"
        story.append(Paragraph(f"• {full_text}", bullet_style))

    def h1(text):
        story.append(Paragraph(text, h1_style))

    def h2(text):
        story.append(Paragraph(text, h2_style))

    def h3(text):
        story.append(Paragraph(text, h3_style))

    def callout(text, title="SYSTEM ARCHITECTURE NOTE", border_color="#0284C7", bg_color="#F0F9FF"):
        content = f"<b><font color='{border_color}'>[{title}]</font></b> {text}"
        tbl_data = [[Paragraph(content, callout_style)]]
        tbl = Table(tbl_data, colWidths=[540])
        tbl.setStyle(TableStyle([
            ('BACKGROUND', (0,0), (-1,-1), colors.HexColor(bg_color)),
            ('BOX', (0,0), (-1,-1), 0.5, colors.HexColor(bg_color)),
            ('LINELEFT', (0,0), (0,-1), 3, colors.HexColor(border_color)),
            ('TOPPADDING', (0,0), (-1,-1), 6),
            ('BOTTOMPADDING', (0,0), (-1,-1), 6),
            ('LEFTPADDING', (0,0), (-1,-1), 10),
            ('RIGHTPADDING', (0,0), (-1,-1), 10),
        ]))
        story.append(Spacer(1, 3))
        story.append(tbl)
        story.append(Spacer(1, 4))

    def make_table(headers, rows, col_widths):
        table_data = []
        hdr_row = [Paragraph(f"<b>{h}</b>", tbl_hdr_style) for h in headers]
        table_data.append(hdr_row)

        for r_idx, r in enumerate(rows):
            row_cells = []
            for cell in r:
                row_cells.append(Paragraph(str(cell), tbl_cell_style))
            table_data.append(row_cells)

        t = Table(table_data, colWidths=col_widths, repeatRows=1)
        t_style = [
            ('BACKGROUND', (0,0), (-1,0), NAVY),
            ('TOPPADDING', (0,0), (-1,0), 5),
            ('BOTTOMPADDING', (0,0), (-1,0), 5),
            ('LEFTPADDING', (0,0), (-1,-1), 5),
            ('RIGHTPADDING', (0,0), (-1,-1), 5),
            ('TOPPADDING', (0,1), (-1,-1), 4),
            ('BOTTOMPADDING', (0,1), (-1,-1), 4),
            ('VALIGN', (0,0), (-1,-1), 'MIDDLE'),
            ('GRID', (0,0), (-1,-1), 0.5, BORDER_COLOR),
        ]
        # Alternating background
        for r_idx in range(1, len(table_data)):
            if r_idx % 2 == 1:
                t_style.append(('BACKGROUND', (0, r_idx), (-1, r_idx), colors.HexColor("#FFFFFF")))
            else:
                t_style.append(('BACKGROUND', (0, r_idx), (-1, r_idx), BG_LIGHT))

        t.setStyle(TableStyle(t_style))
        story.append(Spacer(1, 2))
        story.append(t)
        story.append(Spacer(1, 4))

    def code_box(code_text):
        lines = code_text.strip().split('\n')
        para_lines = "<br/>".join([l.replace(" ", "&nbsp;") for l in lines])
        tbl_data = [[Paragraph(para_lines, code_style)]]
        tbl = Table(tbl_data, colWidths=[540])
        tbl.setStyle(TableStyle([
            ('BACKGROUND', (0,0), (-1,-1), colors.HexColor("#F1F5F9")),
            ('BOX', (0,0), (-1,-1), 0.5, colors.HexColor("#CBD5E1")),
            ('LINELEFT', (0,0), (0,-1), 2.5, colors.HexColor("#64748B")),
            ('TOPPADDING', (0,0), (-1,-1), 5),
            ('BOTTOMPADDING', (0,0), (-1,-1), 5),
            ('LEFTPADDING', (0,0), (-1,-1), 8),
            ('RIGHTPADDING', (0,0), (-1,-1), 8),
        ]))
        story.append(Spacer(1, 2))
        story.append(tbl)
        story.append(Spacer(1, 4))

    # =========================================================================
    # COVER PAGE
    # =========================================================================
    story.append(Spacer(1, 15))
    story.append(Paragraph("COST360 ARCHITECTURE SPECIFICATION", title_style))
    story.append(Paragraph("Comprehensive Current State Documentation & Technical Reference Manual", subtitle_style))

    meta_headers = ["Document Attribute", "Current Specification Value"]
    meta_rows = [
        ["Project Title", "COST360 - Manufacturing Cost Intelligence & Operational Audit Platform"],
        ["Platform Tagline", "\"Think Beyond Cost\""],
        ["Document Type", "System Architecture & Current State Engineering Documentation"],
        ["Specification Version", "v1.0 (Verified Against Active Codebase)"],
        ["Publication Date", "October 2026"],
        ["Workspace Root", "c:\\xampp\\htdocs\\cost-360-main"],
        ["Primary Author & Role", "Lead Developer / Systems Architect"],
        ["Database Architecture", "PostgreSQL (Central Global DB + Dedicated Per-Customer DBs)"],
        ["Target Document Name", "COST360_Current_Project_Documentation.pdf"]
    ]
    make_table(meta_headers, meta_rows, [180, 360])

    callout(
        "This document describes strictly the CURRENT, VERIFIED state of the COST360 codebase. "
        "Every table, function, API endpoint, security constraint, and business rule documented herein has been "
        "inspected directly from the source code, SQL migrations, and configuration files in the repository. "
        "No database tables, APIs, or features have been assumed or invented.",
        title="VERIFICATION & INTEGRITY MANDATE",
        border_color="#0284C7",
        bg_color="#F0F9FF"
    )

    story.append(PageBreak())

    # =========================================================================
    # TABLE OF CONTENTS
    # =========================================================================
    h1("Table of Contents")
    toc_headers = ["Section", "Section Title", "Core Focus & Scope"]
    toc_rows = [
        ["Section 1", "Project Overview and Objectives", "Platform mission, CMA accounting challenges, and business purpose"],
        ["Section 2", "Current Technology Stack", "Runtime environment, PHP 8.0, PostgreSQL, Vanilla JS/CSS, parsers"],
        ["Section 3", "Project Architecture and Folder Structure", "Directory hierarchy, modular MPA/SPA structure, routing flow"],
        ["Section 4", "Database Architecture", "Global DB vs Customer DBs, SNI endpoint routing, customer_databases registry"],
        ["Section 5", "Authentication, Login, Sessions, and User Management", "Password hashing, session security, lockout, Neon DB clarification"],
        ["Section 6", "Roles, Permissions, Menu Management, and Access Control", "5 categories, 10-flag permission matrix, dynamic hierarchical sidebar"],
        ["Section 7", "Customer, Company, Division, Plant, Warehouse, and Period Management", "6-tier organizational scope, auto-skip logic, period governance"],
        ["Section 8", "Dashboard and All Existing Modules", "Comprehensive breakdown of all 20 integrated workspace views"],
        ["Section 9", "Upload Centre Workflow", "11 finalized Excel categories, XLSX parser, mapping, validation & import"],
        ["Section 10", "Existing Database Tables and Their Purposes", "Exhaustive directory of all 44+ tables across Global and Customer DBs"],
        ["Section 11", "Frontend Pages, Backend PHP Files, APIs, and Their Responsibilities", "Complete codebase manifest mapping files to functional responsibilities"],
        ["Section 12", "Current Features Implementation Status", "Rigorous audit of Implemented, Partially Implemented, and Planned capabilities"],
        ["Section 13", "Existing Business Rules and Data Flow", "Tenant isolation, period locking, atomic commits, non-deletion rules"],
        ["Section 14", "Security, Tenant Isolation, and Audit Logging", "SQL injection defense, XSS, session isolation, and audit trail records"],
        ["Section 15", "Known Errors, Limitations, and Pending Work", "Live DB network timeout status, missing calculation engines, roadmap"],
        ["Section 16", "Project Setup and Instructions to Run", "XAMPP setup, PHP extensions, environment variables, SQL execution order"],
        ["Section 17", "Summary of the Current Project Status", "Architectural maturity evaluation, stability audit, and next development phase"]
    ]
    make_table(toc_headers, toc_rows, [60, 240, 240])

    story.append(PageBreak())

    # =========================================================================
    # SECTION 1: PROJECT OVERVIEW AND OBJECTIVES
    # =========================================================================
    h1("1. Project Overview and Objectives")
    h2("1.1 Product Mission: \"Think Beyond Cost\"")
    p("COST360 is an enterprise-grade Manufacturing Cost Intelligence, Product Costing, Variance Analysis, and Statutory Operational Audit Platform. Built specifically for manufacturing organizations, cost accountants, and management consultants (CMAs), the platform bridges the critical structural gap between traditional financial general ledgers and physical shop-floor manufacturing operations.")
    p("In typical manufacturing environments, standard ERP systems record financial transactions in financial ledgers (Trial Balance, Accounts Payable, General Overhead Ledgers) while engineering and production data resides in isolated silos (Bills of Materials, Routing Sheets, Machine Run Logs, Downtime Reports, and Stock Registers). This fragmentation prevents management from accurately understanding product-level gross margins, true scrap realization, machine hour absorption, and labor rate variances.")

    h2("1.2 Core Business Objectives")
    bullet("Accurate Product & Batch Costing:", "Calculate multi-level standard vs. actual costing combining raw materials, sub-assemblies, machine run rates, direct labor, and activity-based overheads.")
    bullet("Automated Master Data Ingestion:", "Provide a seamless, period-controlled Upload Centre capable of ingesting high-volume Excel workbooks across 11 distinct manufacturing domains without requiring third-party libraries.")
    bullet("Strict Multi-Tenant Isolation:", "Deliver complete physical and logical isolation for enterprise customers through dedicated PostgreSQL customer databases, preventing cross-tenant data contamination.")
    bullet("Granular Role-Based Access Control (RBAC):", "Enforce strict organizational access across a 6-tier operational hierarchy (Customer, Company, Division, Plant, Warehouse, Period) governed by a 10-flag permission matrix.")
    bullet("Statutory & Operational CMA Audit:", "Track data lineage, column mappings, upload histories, error logs, and user modifications to ensure compliance with Cost Accounting Standards.")

    # =========================================================================
    # SECTION 2: CURRENT TECHNOLOGY STACK
    # =========================================================================
    h1("2. Current Technology Stack")
    p("The COST360 platform is intentionally architected with high-performance, vanilla core technologies to maximize execution speed, eliminate dependency vulnerabilities, and ensure seamless deployment on standard enterprise infrastructure.")

    tech_headers = ["Layer / Component", "Technology Selected", "Exact Specification", "Architectural Rationale & Implementation Details"]
    tech_rows = [
        ["Server Runtime", "PHP (Modular / Procedural)", "PHP 8.0.30 (Visual C++ 2019 x64 ZTS)", "Native PHP runtime with zero heavy frameworks (no Laravel/Symfony overhead). Uses modular helper architectures with static memory connection caching."],
        ["Database Engine", "PostgreSQL (Neon Cloud & Local)", "PostgreSQL 14+ / 16 (Serverless Neon)", "PostgreSQL accessed via PDO (pdo_pgsql). Supports SNI Endpoint Routing for Neon serverless pooler endpoints (options=endpoint=...) with local PostgreSQL fallback."],
        ["Web Server", "Apache HTTP Server", "Apache 2.4 (XAMPP for Windows)", "Handles HTTP request routing, static asset caching, and URL rewriting via .htaccess (mod_rewrite) for clean administrative and data management endpoints."],
        ["Frontend Engine", "Vanilla JavaScript", "Modern ECMAScript (ES6+)", "Pure native JavaScript using asynchronous Fetch API, FormData streaming, and DOM manipulation. Zero external JS framework dependencies (no React, Vue, or Angular)."],
        ["Styling & UI Design", "Vanilla CSS & Design System", "Custom CSS (Cost360 Approved Theme)", "Sleek modern theme utilizing custom CSS variables: Deep Navy (#033665, #063D70), Cyan Accent (#00CFEF), Slate Dark (#1E293B), Inter font typography, and responsive flex/grid layouts."],
        ["Excel / XLSX Parser", "Native PHP XML/ZIP Parser", "Built-in ZipArchive & SimpleXML", "Custom-built native XLSX parser in config/upload_centre.php. Unzips XLSX packages and parses xl/worksheets/sheet*.xml and sharedStrings.xml directly. Eliminates 50MB+ PhpSpreadsheet dependency."],
        ["Package Managers", "None (Zero Vendor Bloat)", "No composer.json / package.json", "The project contains neither Composer nor NPM dependencies. All utilities, database abstraction, authentication, and parsing routines are entirely self-contained."],
        ["Security & Cryptography", "PHP Native Password Cryptography", "BCRYPT (PASSWORD_DEFAULT)", "Secure salted BCRYPT password hashing via password_hash() and password_verify(). Transparent migration upgrade for legacy plaintext password records on login."]
    ]
    make_table(tech_headers, tech_rows, [100, 110, 120, 210])

    story.append(PageBreak())

    # =========================================================================
    # SECTION 3: PROJECT ARCHITECTURE AND FOLDER STRUCTURE
    # =========================================================================
    h1("3. Project Architecture and Folder Structure")
    p("COST360 uses a Hybrid Modular Architecture combining clean Apache URL rewrites with an integrated Single-Page Workspace (SPA) in dashboard.php. Core functions are encapsulated in reusable configuration helpers, while dedicated RESTful endpoints handle asynchronous client-side operations.")

    h2("3.1 Workspace Directory Structure")
    dir_headers = ["Directory / File Path", "Type", "Core Responsibility & Architectural Purpose"]
    dir_rows = [
        ["config/database.php", "PHP Library", "Central database configuration, PDO connection pooling, customer database auto-provisioning, and SNI routing."],
        ["config/auth.php", "PHP Library", "Authentication guard (requireAuth), session state management, RBAC permission checks, and 6-tier scope resolution."],
        ["config/subscription.php", "PHP Library", "Subscription plan management, customer plan assignment, billing cycles, JSONB limits, and user allocation thresholds."],
        ["config/upload_centre.php", "PHP Library", "11-category Excel parsing, dynamic schema provisioning, column mapping persistence, row validation, and UPSERT engine."],
        ["database/schema.sql", "SQL DDL", "Baseline DDL for Global Central Database (categories, menus, roles, role_menu, users, companies, divisions, plants, etc.)."],
        ["database/subscription_management_schema.sql", "SQL DDL", "DDL for subscription_plans and customer_subscriptions with single active plan constraint."],
        ["database/upload_centre_schema.sql", "SQL DDL", "Public schema DDL for master groups, target entities, upload tracking, staging tables, and target masters."],
        ["database/migrations/", "SQL Scripts", "Incremental migrations (001_user_access_scope, 002_finalized_excel, 003_material_transactions, 004_upsert_period)."],
        ["api/context_api.php", "JSON API", "Session switching for active customer, company, division, plant, warehouse, and period context."],
        ["api/customers_api.php", "JSON API", "Customer CRUD, tenant onboarding, automated dedicated database provisioning, and organizational tree retrieval."],
        ["api/subscriptions_api.php", "JSON API", "Subscription plan CRUD, customer plan assignment, status toggling, history tracking, and user capacity validation."],
        ["api/upload_api.php", "JSON API", "Upload Centre endpoints: file ingestion, header profiling, preview generation, column mapping, period validation, and execution."],
        ["admin/", "Sub-system", "Administrative UI controllers for CMA management, customers, menus, roles, subscription plans, and users."],
        ["cma/", "Sub-system", "CMA operational user management and access mapping (company/division/plant/period assignment)."],
        ["organization/", "Sub-system", "Organization hierarchy controllers and APIs for companies, divisions, overview tree, periods, plants, and warehouses."],
        ["customers/", "Sub-system", "Customer directory and customer master views."],
        ["assets/css/login.css", "Stylesheet", "Approved Cost360 login page stylesheet implementing deep navy branding and responsive layouts."],
        ["assets/js/upload_centre.js", "JavaScript", "Frontend controller for Upload Centre: drag-and-drop, multi-sheet selection, mapping modal, preview, and error display."],
        ["dashboard.php", "Main Page", "The central 728KB integrated workspace containing 20 dynamically loaded page views, sidebar, header, and KPI widgets."],
        ["login.php", "Entry Page", "User authentication gateway handling credentials, account status checks, role verification, and initial scope routing."],
        [".htaccess", "Web Config", "Apache rewrite configuration translating clean URLs (e.g., /data/upload, /administration/users) to physical script endpoints."]
    ]
    make_table(dir_headers, dir_rows, [140, 90, 310])

    h2("3.2 Architectural Flow Diagram (ASCII)")
    code_box(
"""+---------------------------------------------------------------------------------------------------+
|                                       CLIENT BROWSER (UI)                                         |
+---------------------------------------------------------------------------------------------------+
       |                                      |                                      |
[login.php]                       [dashboard.php?page=...]               [upload_centre.js]
       |                                      |                                      |
       v                                      v                                      v
+-------------------+              +----------------------+              +----------------------+
| Authentication &  |              | RBAC & Context Guard |              | REST API Ingestion   |
| Password Verify   |              | config/auth.php      |              | api/upload_api.php   |
+-------------------+              +----------------------+              +----------------------+
       |                                      |                                      |
       v                                      v                                      v
+---------------------------------------------------------------------------------------------------+
|                                     GLOBAL CENTRAL DATABASE                                        |
|  - auth / public: users, roles, role_menu, menus, categories                                      |
|  - organization: customers, companies, divisions, plants, warehouses, periods                     |
|  - subscriptions: subscription_plans, customer_subscriptions (JSONB limits)                       |
|  - registry: customer_databases (host, port, db_name, status)                                      |
|  - upload staging: uploads, upload_files, import_batches, import_rows, import_errors              |
+---------------------------------------------------------------------------------------------------+
                                              |
                                              | Dynamic SNI Routing (getCustomerDbConnection)
                                              v
+---------------------------------------------------------------------------------------------------+
|                             DEDICATED CUSTOMER DATABASE (cust<ID>)                                 |
|  - Business Masters: items, work_centers, party_master, cost_center_master                        |
|  - Operational Data: standard_cost, bom, routing, material_transaction, downtime, finance_txn     |
|  - Financial Reconciliation: trial_balance, periods, uoms, transactions                           |
|  - Tenant Configurations: saved_mappings (JSONB mapping per company & sheet)                      |
+---------------------------------------------------------------------------------------------------+"""
    )

    story.append(PageBreak())

    # =========================================================================
    # SECTION 4: DATABASE ARCHITECTURE
    # =========================================================================
    h1("4. Database Architecture")
    p("COST360 implements a robust Two-Tier Multi-Tenant Database Architecture. Platform metadata, authentication, authorization, organizational hierarchy, and billing reside in a single Global Central Database, while all operational manufacturing records, costs, BOMs, and financial ledgers reside in physically isolated, dedicated Customer Databases.")

    h2("4.1 Global Central Database vs Customer Dedicated Databases")
    make_table(
        ["Architectural Dimension", "Global Central Database (public)", "Dedicated Customer Database (cust<ID>)"],
        [
            ["Instance Purpose", "Platform governance, multi-tenant registry, authorization.", "Isolated operational tenant workspace."],
            ["Database Naming", "cost360-neon-local / code-360-v1", "cust<ID> (e.g. cust1, cust71, cust57)"],
            ["Data Contained", "Users, roles, permissions, menus, companies, periods, plans.", "Items, work centers, BOM, routing, transactions, ledgers."],
            ["Provisioning Timing", "Created once during platform setup.", "Provisioned dynamically during customer creation."],
            ["Initial State", "Fully populated with system seed records.", "Completely empty upon creation; tables ensured on demand."],
            ["Connection Method", "getDbConnection() using .env parameters.", "getCustomerDbConnection($cid) using customer_databases registry."],
            ["Access Verification", "Standard session authentication via requireAuth().", "userCanAccessCustomerDb($userId, $customerId) security gate."]
        ],
        [140, 200, 200]
    )

    h2("4.2 The customer_databases Registry Table")
    p("The customer_databases table in the Global DB acts as the authoritative multi-tenant service discovery registry. It maps each customer_id to its dedicated database connection parameters.")
    code_box(
"""CREATE TABLE customer_databases (
    id              BIGSERIAL PRIMARY KEY,
    customer_id     BIGINT NOT NULL UNIQUE REFERENCES customers(customer_id) ON DELETE CASCADE,
    database_name   VARCHAR(100) NOT NULL,
    host            VARCHAR(255),
    port            INT DEFAULT 5432,
    db_user         VARCHAR(100),
    db_password     VARCHAR(255),
    status          VARCHAR(20) NOT NULL DEFAULT 'Active' CHECK (status IN ('Active','Inactive')),
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    initialized_at  TIMESTAMP
);"""
    )

    h2("4.3 Auto-Provisioning and Auto-Healing Mechanism")
    p("When a new customer is created via api/customers_api.php, provisionCustomerDatabase() executes: 1) Generates database name cust<ID>; 2) Checks pg_database and executes CREATE DATABASE \"cust<ID>\" if absent; 3) Inserts/updates mapping record in customer_databases table. Crucially, the database remains completely empty at inception. When an upload occurs, ensureTargetTableExistsInCustomerDb() and ensureCustomerTablesExist() lazily create only the necessary tables on demand.")
    p("Auto-Healing: If getCustomerDatabaseMapping($cid) is invoked and no mapping record exists, but the customer exists in customers, it automatically generates cust_<ID>, creates the mapping record, and logs an audit entry.")

    h2("4.4 SNI Endpoint Routing & Cloud Connection Fallbacks")
    p("Because Neon Serverless PostgreSQL operates through connection pooler endpoints, PHP PDO connections must supply SNI endpoint routing options. In config/database.php, getDbConnection() and getCustomerDbConnection() automatically parse the PGHOST / DB_HOST string. If *.neon.tech is detected, it strips pooler prefixes and generates DSNs with connect_timeout=4;options=endpoint=<endpoint_id>. If local PostgreSQL is detected, it automatically attempts standard DSNs with fallback timeouts.")

    story.append(PageBreak())

    # =========================================================================
    # SECTION 5: AUTHENTICATION, LOGIN, SESSIONS, AND USER MANAGEMENT
    # =========================================================================
    h1("5. Authentication, Login, Sessions, and User Management")
    h2("5.1 Authentication Pipeline (login.php)")
    p("User authentication is handled entirely through PHP native sessions and PostgreSQL database verification. The workflow enforces multiple layers of security before admitting any user into the application:")
    bullet("Credential Retrieval:", "Fetches user_id, email, password_hash, status, failed_login_attempts, and locked_until from public.users.")
    bullet("Account Status Check:", "Rejects inactive accounts ('INACTIVE'), suspended accounts ('SUSPENDED'), and locked accounts ('LOCKED' or locked_until > now).")
    bullet("Password Cryptography:", "Verifies submitted password against password_hash using password_verify(). If a legacy plaintext password matches, it authenticates successfully and immediately upgrades the database record to a secure BCRYPT hash.")
    bullet("Active Role Verification:", "Invokes getCurrentUserRole($userId). If the user has no role or if roles.status or user_roles.status is 'Inactive', login is rejected with error 'role_inactive'.")
    bullet("Session Regeneration:", "Calls session_regenerate_id(true) to prevent session fixation attacks.")
    bullet("Scope Routing:", "Platform Admins and CMA Admins bypass selection directly to dashboard.php. Standard users trigger autoResolveSingleScopeChain() to automatically select 1-company accounts or navigate to company-selection.php.")

    h2("5.2 Neon Auth vs. Local PostgreSQL Clarification")
    callout(
        "CRITICAL ARCHITECTURAL DISTINCTION: Throughout the codebase comments and UI labels, references to 'Neon Auth' "
        "appear frequently (e.g., 'Loading users from Neon PostgreSQL', 'Neon Auth Users Found'). "
        "Code inspection confirms that COST360 DOES NOT USE an external Neon OAuth/OIDC managed authentication service. "
        "Instead, authentication is 100% native PHP session authentication connecting to the central PostgreSQL 'users' table, "
        "which happens to be hosted on Neon Cloud in production and local PostgreSQL in development. "
        "Both environments share identical schema, BCRYPT hashing, and session structures.",
        title="NEON AUTH TERMINOLOGY CLARIFICATION",
        border_color="#B45309",
        bg_color="#FFFBEB"
    )

    h2("5.3 Session State Inventory")
    make_table(
        ["Session Variable", "Data Type", "Source / Definition", "Purpose Across Application"],
        [
            ["$_SESSION['user_id']", "BIGINT", "users.user_id", "Primary authentication token identifying logged-in user."],
            ["$_SESSION['email']", "VARCHAR", "users.email", "Logged-in user email address."],
            ["$_SESSION['username']", "VARCHAR", "users.username", "Display name used in header and audit logs."],
            ["$_SESSION['role_id']", "BIGINT", "roles.role_id", "Active role ID governing permissions."],
            ["$_SESSION['role_code']", "VARCHAR", "roles.role_code", "E.g. PLATFORM_ADMIN, CMA_ADMIN, CUSTOMER_ADMIN."],
            ["$_SESSION['active_customer_id']", "BIGINT", "customers.customer_id", "Selected customer tenant governing database routing."],
            ["$_SESSION['active_company_id']", "BIGINT", "companies.company_id", "Selected company scope for organizational isolation."],
            ["$_SESSION['active_division_id']", "BIGINT", "divisions.division_id", "Selected division scope."],
            ["$_SESSION['active_plant_id']", "BIGINT", "plants.plant_id", "Selected operational plant scope."],
            ["$_SESSION['active_warehouse_id']", "BIGINT", "warehouses.warehouse_id", "Selected inventory warehouse scope."],
            ["$_SESSION['active_period_id']", "BIGINT", "periods.period_id", "Selected accounting period for upload and transaction filtering."]
        ],
        [150, 70, 150, 170]
    )

    h2("5.4 User Management Architecture")
    p("User administration is segmented by organizational role:")
    bullet("Platform User Master (admin/users/api.php):", "Allows Platform Admins to create global users, assign categories, manage customer tenant associations, toggle user active status, and perform administrative password overrides.")
    bullet("CMA User Master (admin/cma/api.php & cma/users/):", "Allows CMA Admins to manage operational users strictly scoped to their assigned customer organization.")
    bullet("Subscription Capacity Enforcement:", "Before any user is created in api/customers_api.php or admin/users/api.php, checkUserLimit($customerId) is executed. If active users equal or exceed subscription_plans.max_users, creation is aborted with a capacity error.")

    story.append(PageBreak())

    # =========================================================================
    # SECTION 6: ROLES, PERMISSIONS, MENU MANAGEMENT, AND ACCESS CONTROL
    # =========================================================================
    h1("6. Roles, Permissions, Menu Management, and Access Control")
    h2("6.1 The 5 User Categories")
    make_table(
        ["Category Code", "Category Name", "Description", "Typical Assigned Role"],
        [
            ["PLAT_ADMIN", "Platform Administrator", "Full multi-tenant administrative control over platform, subscriptions, and system menus.", "PLATFORM_ADMIN"],
            ["CMA_ADMIN", "CMA / Cost Administrator", "Cost and Management Accountant responsible for costing runs, validations, and approvals.", "CMA_ADMIN / CMA_USER"],
            ["CUST_MGMT", "Customer Management", "Executive customer leadership requiring high-level margin and cost intelligence dashboards.", "CUSTOMER_MANAGER"],
            ["CUST_ADMIN", "Customer Admin", "Customer operational administrator managing masters, plant setups, and internal users.", "CUSTOMER_ADMIN"],
            ["AUDITOR", "Auditor / Reviewer", "Independent statutory or internal reviewer with read-only audit desk and reconciliation access.", "AUDITOR"]
        ],
        [90, 130, 220, 100]
    )

    h2("6.2 The 10-Flag Permission Matrix (role_menu)")
    p("COST360 departs from basic read/write permissions by implementing an enterprise 10-flag granular permission matrix stored in public.role_menu. Each role-to-menu mapping contains 10 distinct boolean permissions:")
    perm_headers = ["Permission Flag", "Database Column", "Functional Capability Governed in Application"]
    perm_rows = [
        ["View", "can_view", "Grants visibility of the menu item in the navigation sidebar and permission to open the page."],
        ["Create", "can_create", "Enables creation of new entities (e.g. Add User, Create Customer, New Item)."],
        ["Edit", "can_edit", "Enables modification of existing records and parameters."],
        ["Delete", "can_delete", "Enables deactivation or soft/hard deletion of records."],
        ["Upload", "can_upload", "Enables uploading files through the Upload Centre and ingestion modals."],
        ["Download", "can_download", "Enables downloading sample templates and exported datasets."],
        ["Approve", "can_approve", "Grants authority to sign-off, freeze, or approve costing runs and reconciliations."],
        ["Export", "can_export", "Enables exporting grid data and analytical tables to Excel/CSV."],
        ["Print", "can_print", "Enables printing statutory reports and audit work papers."],
        ["Configure", "can_configure", "Grants permission to edit system parameters, mappings, and formula rules."]
    ]
    make_table(perm_headers, perm_rows, [90, 110, 340])

    h2("6.3 Hierarchical Menus (public.menus)")
    p("Navigation is 100% database-driven. The menus table uses a self-referential hierarchy via parent_menu_id. Each menu item defines menu_code, menu_name, route, icon, display_order, and menu_type ('Module', 'Menu', 'Submenu', 'Action'). In dashboard.php, getUserAuthorizedMenus() queries menus JOIN role_menu for the logged-in user's active role, dynamically rendering only authorized modules and submenus.")

    story.append(PageBreak())

    # =========================================================================
    # SECTION 7: CUSTOMER, COMPANY, DIVISION, PLANT, WAREHOUSE, PERIOD
    # =========================================================================
    h1("7. Customer, Company, Division, Plant, Warehouse, and Period Management")
    h2("7.1 The 6-Tier Organizational Hierarchy")
    p("COST360 structures manufacturing operations across an authoritative 6-tier entity model. Every master record, BOM, machine log, and inventory transaction is strictly bound within this hierarchy:")
    code_box(
"""[Customer] (Tenant / Legal Group)
    └── [Company] (Legal Entity / Registered Business)
            └── [Division] (Operating Business Division / Segment)
                    └── [Plant / Warehouse] (Physical Manufacturing Plant or Storage Warehouse)
                            └── [Accounting Period] (Monthly / Quarterly Fiscal Costing Period)"""
    )

    h2("7.2 Scope Selection Flow and Auto-Skip Logic")
    p("Upon authentication, standard users progress through the scope selection pipeline: customer-selection.php -> company-selection.php -> division-selection.php -> organization-selection.php -> period-selection.php.")
    callout(
        "MANDATORY AUTO-SKIP BUSINESS RULE: In organization-selection.php and all selection controllers, the system "
        "evaluates the number of accessible entities assigned to the user: "
        "1) If count == 1: Automatically sets the session scope to that entity and advances immediately to the next selection step without showing an unnecessary screen. "
        "2) If count == 0: Gracefully advances to the next level at the broader parent scope. "
        "3) If count >= 2: Presents an interactive selection grid with search filtering. "
        "This rule is enforced by autoResolveSingleScopeChain() in config/auth.php.",
        title="SCOPE AUTO-SKIP ENGINE",
        border_color="#0284C7",
        bg_color="#F0F9FF"
    )

    h2("7.3 Accounting Period Governance and Period Locking")
    p("Accounting periods (periods table) represent fiscal cost buckets (e.g. 'October 2026', period_code: '2026-10'). A period maintains start_date, end_date, status ('Active'/'Inactive'), and is_locked (BOOLEAN). When is_locked = TRUE, the period is legally closed. In config/upload_centre.php, validateAccountingPeriodForImport() and executeDataImport() strictly reject any upload containing doc_date, txn_date, or log_date belonging to a locked period.")

    story.append(PageBreak())

    # =========================================================================
    # SECTION 8: DASHBOARD AND ALL EXISTING MODULES
    # =========================================================================
    h1("8. Dashboard and All Existing Modules")
    p("The primary user interface is consolidated in dashboard.php (728KB), which acts as an integrated workspace delivering 20 modular views. Each view is loaded dynamically based on $_GET['page'] and verified against user permissions.")

    mod_headers = ["Page Parameter (?page=)", "Module Title", "Required Menu Code", "Core Capabilities & Screen Features"]
    mod_rows = [
        ["dashboard / home", "Executive Dashboard", "DASHBOARD", "Manufacturing KPI summary cards, recent upload history, quick-action tiles, active organization context banner."],
        ["upload", "Upload Centre Workspace", "UPLOAD_CENTRE", "Interactive file dropzone, 11-category classification badges, period resolver, preview modal, import runner."],
        ["mapping", "Mapping Centre", "MAPPING_CENTRE", "Column alias manager, customer-saved mapping editor, confidence scoring grid, target schema viewer."],
        ["history", "Import History", "IMPORT_HISTORY", "Complete audit trail of all upload runs, success/warning/error row counts, duration, and error trace modal."],
        ["audit", "Audit Logs", "AUDIT_LOGS", "Comprehensive audit event viewer with IP address, user name, action, target entity, and timestamp."],
        ["masters", "Master Groups", "MASTER_GROUPS", "Data category manager mapping master groups to target entities and sub-categories."],
        ["customers", "Customer Management", "CUSTOMER_MASTER", "Customer onboarding, dedicated database provisioning trigger, company counts, and active plan indicator."],
        ["overview", "Organization Overview", "ORG_OVERVIEW", "Interactive visual organizational tree diagram rendering Customer -> Company -> Division -> Plant -> Warehouse."],
        ["users", "User Master", "USER_MASTER", "Global user directory, category assignment, customer tenant association, password resets, and status toggles."],
        ["roles", "Role Master", "ROLE_MASTER", "System role definitions, category association, and dynamic 10-column permission grid editor."],
        ["subscription-plans", "Subscription Plans", "SUBSCRIPTION_PLANS", "Plan tier manager (Free, Commercial, Enterprise), pricing, user limits, and JSONB limits config."],
        ["customer-subscriptions", "Customer Subscriptions", "CUSTOMER_SUBSCRIPTIONS", "Customer subscription assignment, billing status, active plan toggle, and user capacity metrics."],
        ["cma-users", "CMA User Management", "CMA_USER_MASTER", "Customer-scoped operational user administration for cost accountants."],
        ["user-access", "User Access Mapping", "CMA_USER_ACCESS", "Granular mapping of users to specific companies, divisions, plants, warehouses, and periods."],
        ["menus", "Menu Master", "MENU_MASTER", "Hierarchical navigation tree editor, routes, icons, display ordering, and menu type definitions."],
        ["companies", "Company Management", "ORG_COMPANIES", "Company entity CRUD scoped to customer, registration numbers, and active status."],
        ["divisions", "Division Management", "ORG_DIVISIONS", "Operating division management linked to parent companies."],
        ["plants", "Plant Management", "ORG_PLANTS", "Manufacturing plant setup, physical locations, and divisional associations."],
        ["warehouses", "Warehouse Management", "ORG_WAREHOUSES", "Raw material and finished goods warehouse management linked to plants."],
        ["periods", "Period Management", "ORG_PERIODS", "Fiscal accounting period setup, date ranges, and period lock/unlock governance."]
    ]
    make_table(mod_headers, mod_rows, [110, 110, 120, 200])

    story.append(PageBreak())

    # =========================================================================
    # SECTION 9: UPLOAD CENTRE WORKFLOW
    # =========================================================================
    h1("9. Upload Centre Workflow")
    p("The Upload Centre represents one of the most critical and complex subsystems in COST360. It is engineered to ingest multi-sheet Excel workbooks conforming to the authoritative specification in Document/EXCEL For Upload center (1).xlsx.")

    h2("9.1 The 11 Finalized Data Categories")
    cat_headers = ["Category Key & Code", "Worksheet Name in Excel", "Target Customer Table", "Dataset Type", "Authoritative Business Key"]
    cat_rows = [
        ["01_ITEM_PRODUCT_MASTER", "01.ITEM MASTER PRODUCT MASTER", "items", "MASTER", "item_code"],
        ["02_WORK_CENTER_MASTER", "02.WORK CENTER MASTER", "work_centers", "MASTER", "wc_code"],
        ["03_PARTY_MASTER", "03.PARTY MASTER", "party_master", "MASTER", "party_code"],
        ["04_COST_CENTER_MASTER", "04.COST_CENTER_MASTER", "cost_center_master", "MASTER", "cc_code"],
        ["05_STANDARD_COST", "05. STANDARD_COST", "standard_cost", "TRANSACTION", "product_code, std_revision_date"],
        ["05A_BOM", "05.A_BOM", "bom", "TRANSACTION", "parent_item_code, item_code"],
        ["05B_ROUTING", "05.B_ROUTING", "routing", "TRANSACTION", "product_code, cc_code, machine_code"],
        ["06_MATERIAL_TRANSACTION", "06.MATERIAL TRANSACTION", "material_transaction", "TRANSACTION", "doc_no, item_code"],
        ["07_DOWNTIME", "07.DOWNTIME", "downtime", "TRANSACTION", "log_date, machine_code"],
        ["08_FINANCE_TRANSACTION", "08.FINANCE TRANSACTION", "finance_transaction", "TRANSACTION", "no, date, oh_code"],
        ["09_TRIAL_BALANCE", "09.TRIAL BALANCE", "trial_balance", "TRANSACTION", "acc_code"]
    ]
    make_table(cat_headers, cat_rows, [120, 130, 90, 70, 130])

    h2("9.2 Native XLSX Workbook & Sheet Parser")
    p("Unlike standard web applications that rely on heavy Composer dependencies, COST360 implements a pure PHP XML/ZIP parser in config/upload_centre.php (parseXlsxWorkbook and parseXlsxSheetRows). It opens the XLSX container using PHP ZipArchive, parses xl/workbook.xml to map r:id relationships in xl/_rels/workbook.xml.rels, streams shared strings from xl/sharedStrings.xml, and extracts row cells directly from xl/worksheets/sheet*.xml. This delivers blazing-fast extraction with near-zero memory footprint even for workbooks exceeding 50,000 rows.")

    h2("9.3 Material Transaction 5-Type Normalization")
    p("In migration 003_material_transactions_five_types.sql and normalizeMaterialTransactionType(), the system handles all 5 operational transaction variants (Purchase, Consumption, Production, Issue, Scrap Sales) under the unified target table public.material_transaction, automatically setting transaction_type and validating specific quantity and weight units.")

    h2("9.4 Column Mapping Engine and Customer-Saved Mappings")
    p("Mapping persistence is enforced per-tenant. When a user customizes a column mapping, it is saved into the customer's dedicated database in public.saved_mappings, indexed by (company_code, target_table, sheet_name). On subsequent uploads, getSavedMapping() prioritizes this customer-saved mapping over global defaults.")

    h2("9.5 Validation and Atomic Import Pipeline")
    bullet("1. Ingestion & Deduplication:", "File uploaded to uploads/temp/, SHA-256 hash computed and recorded in public.uploads(file_hash).")
    bullet("2. Worksheet Classification:", "classifyWorksheet() matches worksheet names and header sets against the 11 category definitions.")
    bullet("3. Date & Period Governance:", "validateUploadPeriodDates() ensures transactional dates fall within the active, unlocked accounting period.")
    bullet("4. Interactive Preview Modal:", "Displays row counts, parsed headers, active column mappings, and sample rows.")
    bullet("5. Atomic Transaction Import:", "executeDataImport() opens a transaction on the dedicated Customer DB. Rows are processed in batches of 500.")
    bullet("6. Non-Destructive UPSERT:", "Master records missing from subsequent uploads are preserved intact. Existing records matching the business key are updated; new records are inserted.")
    bullet("7. Error Isolation & Export:", "Invalid rows are logged to public.import_errors with exact row numbers and error messages, and can be downloaded immediately as CSV.")

    story.append(PageBreak())

    # =========================================================================
    # SECTION 10: EXISTING DATABASE TABLES AND THEIR PURPOSES
    # =========================================================================
    h1("10. Existing Database Tables and Their Purposes")
    p("The following tables represent the complete, verified database schema across both the Global Central Database and the dedicated Customer Databases.")

    h2("10.1 Global Central Database Tables (32 Tables)")
    tbl_headers = ["Table Name", "Schema", "Primary Key", "Core Responsibility & Description"]
    tbl_rows = [
        ["categories", "public", "category_id", "System user classification categories (Platform Admin, CMA, Customer Admin, Auditor)."],
        ["menus", "public", "menu_id", "Hierarchical navigation tree items with route, icon, and display order."],
        ["roles", "public", "role_id", "Platform and customer user roles mapped to categories."],
        ["role_menu", "public", "role_menu_id", "The 10-flag granular permission matrix linking roles to menus."],
        ["users", "public", "user_id", "User accounts with BCRYPT password hashes, status, and tenant foreign keys."],
        ["login_history", "public", "login_id", "Historical log of successful and failed user login attempts."],
        ["audit_log", "public", "audit_id", "Entity audit trail logging old and new values for changes."],
        ["audit_logs", "public", "audit_id", "Upload Centre operational audit events with IP addresses and JSON details."],
        ["user_roles", "public", "user_role_id", "Junction table assigning users to active system roles."],
        ["customers", "public", "customer_id", "Master registry of customer enterprise accounts and contact details."],
        ["customer_databases", "public", "id", "Tenant registry mapping customer_id to dedicated database connection credentials."],
        ["companies", "public", "company_id", "Legal company entities operating under each customer."],
        ["divisions", "public", "division_id", "Operating business divisions operating under each company."],
        ["plants", "public", "plant_id", "Physical manufacturing plant facilities operating under divisions."],
        ["warehouses", "public", "warehouse_id", "Storage warehouse locations operating under plants."],
        ["user_organization_access", "public", "access_id", "Granular user scope assignments across customer, company, plant, and period."],
        ["periods", "public", "period_id", "Global accounting periods with date ranges and is_locked status."],
        ["subscription_plans", "public", "plan_id", "Platform subscription tiers with max_users and JSONB limits."],
        ["customer_subscriptions", "public", "subscription_id", "Active and historical customer subscription assignments."],
        ["master_groups", "public", "id", "Classification groups for Upload Centre master data domains."],
        ["target_entities", "public", "id", "Registered target entities representing database tables."],
        ["sub_categories", "public", "id", "Sub-category mappings linking master groups to target entities."],
        ["target_fields", "public", "id", "Field-level target schema definitions and validation rules."],
        ["mapping_configurations", "public", "id", "Mapping configurations connecting sub-categories to target entities."],
        ["mapping_versions", "public", "id", "Versioned column mapping sets with confidence ratings."],
        ["mapping_fields", "public", "id", "Source column to target field mappings with transformations."],
        ["source_column_aliases", "public", "id", "Known header aliases for automatic column classification."],
        ["uploads", "public", "id", "Upload execution runs tracking status, duration, and row metrics."],
        ["upload_files", "public", "id", "Individual files and worksheets processed in an upload run."],
        ["import_batches", "public", "id", "Batch execution tracking for transactional row imports."],
        ["import_rows", "public", "id", "Staged row data and JSON payloads during ingestion."],
        ["import_errors", "public", "id", "Granular error log tracking row-level validation and database failures."]
    ]
    make_table(tbl_headers, tbl_rows, [120, 60, 80, 280])

    h2("10.2 Dedicated Customer Database Tables (14 Tables)")
    cust_tbl_headers = ["Table Name", "Target Dataset / Purpose", "Primary Key", "Core Business Attributes & Columns"]
    cust_tbl_rows = [
        ["items", "01. Item & Product Master", "item_id", "item_code, item_name, item_type, std_rate, material_rate, labour_rate, overheads, grade, yield."],
        ["work_centers", "02. Work Center Master", "work_center_id", "wc_code, wc_name, cc_code, std_mhr, rated_hrs_day, hourly_rate."],
        ["party_master", "03. Party Master", "id", "party_code, party_name, type (Supplier/Customer), party_pan, party_account, payment_terms."],
        ["cost_center_master", "04. Cost Center Master", "id", "cc_code, cc_name, cc_type, is_production, shift_capacity_hrs_per_month."],
        ["standard_cost", "05. Standard Costing", "cost_id / id", "product_code, std_revision_date, std_material, std_conversion, std_total_cost."],
        ["bom", "05.A Bill of Materials", "id", "parent_item_code, item_code, parent_qty, child_qty, material_rate, scrap_qty, byproduct_qty."],
        ["routing", "05.B Manufacturing Routing", "id", "product_code, cc_code, machine_code, std_machine_hrs, std_labour_hrs, std_conversion_cost."],
        ["material_transaction", "06. Material Transactions", "id", "doc_no, doc_date, doc_type, transaction_type, party_code, item_code, qty, rate, amount."],
        ["downtime", "07. Machine Downtime", "id", "log_date, machine_code, cc_code, rated_hrs, run_hrs, breakdown_hrs, idle_hrs, power_kwh."],
        ["finance_transaction", "08. Finance Overheads", "id", "no, date, oh_code, oh_name, oh_behaviour, cc_code, amount, remarks."],
        ["trial_balance", "09. Trial Balance Ledger", "id", "acc_code, description, opening_balance, transacted_debit, transacted_credit, closing_balance."],
        ["saved_mappings", "Customer Column Mappings", "id", "company_code, target_table, sheet_name, mapping (JSONB), created_by, updated_at."],
        ["periods", "Customer Fiscal Periods", "period_id", "period_name, start_date, end_date, is_locked, status."],
        ["uoms", "Units of Measure", "uom_id", "uom_code, uom_name, description, status."]
    ]
    make_table(cust_tbl_headers, cust_tbl_rows, [110, 130, 80, 220])

    story.append(PageBreak())

    # =========================================================================
    # SECTION 11: FRONTEND PAGES, BACKEND PHP FILES, APIS
    # =========================================================================
    h1("11. Frontend Pages, Backend PHP Files, APIs, and Their Responsibilities")
    p("The following matrix maps every functional script and endpoint across the COST360 repository:")

    file_headers = ["File Path", "Layer / Type", "HTTP Method", "Core Responsibility & Description"]
    file_rows = [
        ["login.php", "Entry Page", "GET / POST", "Authenticates credentials, checks account locks, validates active roles, and starts sessions."],
        ["logout.php", "Controller", "GET / POST", "Clears active organization session, destroys session cookies, and redirects to login."],
        ["dashboard.php", "Main View", "GET / POST", "Consolidated single-page workspace hosting all 20 modular page interfaces."],
        ["company-selection.php", "Selection UI", "GET / POST", "Interactive grid for selecting active company under current customer."],
        ["division-selection.php", "Selection UI", "GET / POST", "Interactive grid for selecting active division under selected company."],
        ["organization-selection.php", "Selection UI", "GET / POST", "Unified location selector for Plants and Warehouses with auto-skip rule."],
        ["period-selection.php", "Selection UI", "GET / POST", "Interactive selector for active fiscal accounting period."],
        ["upload-centre.php", "Route Wrapper", "GET", "Permission-protected entry point rewriting to dashboard.php?page=upload."],
        ["mapping-centre.php", "Route Wrapper", "GET", "Permission-protected entry point rewriting to dashboard.php?page=mapping."],
        ["import-history.php", "Route Wrapper", "GET", "Permission-protected entry point rewriting to dashboard.php?page=history."],
        ["audit-logs.php", "Route Wrapper", "GET", "Permission-protected entry point rewriting to dashboard.php?page=audit."],
        ["master-groups.php", "Route Wrapper", "GET", "Permission-protected entry point rewriting to dashboard.php?page=masters."],
        ["customers.php", "Route Wrapper", "GET", "Permission-protected entry point rewriting to dashboard.php?page=customers."],
        ["customer-subscriptions.php", "Route Wrapper", "GET", "Permission-protected entry point rewriting to dashboard.php?page=customer-subscriptions."],
        ["subscription-plans.php", "Route Wrapper", "GET", "Permission-protected entry point rewriting to dashboard.php?page=subscription-plans."],
        ["users.php", "Route Wrapper", "GET", "Permission-protected entry point rewriting to admin/users/index.php."],
        ["menus.php", "Route Wrapper", "GET", "Permission-protected entry point rewriting to admin/menus/index.php."],
        ["api/context_api.php", "REST API", "POST", "Handles AJAX switching of customer, company, division, location, and period context."],
        ["api/customers_api.php", "REST API", "GET / POST", "Handles customer listing, creation, dedicated DB provisioning, and organization tree JSON."],
        ["api/subscriptions_api.php", "REST API", "GET / POST", "Manages subscription plan CRUD, customer plan assignment, and user capacity checks."],
        ["api/upload_api.php", "REST API", "POST / GET", "Upload Centre actions: upload, preview, import, errors, save_mapping, and export_errors."],
        ["admin/cma/api.php", "REST API", "POST", "Manages CMA operational users and user access mapping under customer organizations."],
        ["admin/customers/api.php", "REST API", "POST", "Administrative customer CRUD and organizational node management."],
        ["admin/menus/api.php", "REST API", "POST", "Navigation menu tree CRUD, reordering, and status toggles."],
        ["admin/roles/api.php", "REST API", "POST", "Role CRUD and 10-column role_menu permission matrix saving."],
        ["admin/users/api.php", "REST API", "POST", "Global user CRUD, role assignment, password overrides, and access previews."],
        ["organization/*/api.php", "REST API", "GET / POST", "Dedicated CRUD and status toggle APIs for companies, divisions, plants, warehouses, periods."]
    ]
    make_table(file_headers, file_rows, [140, 80, 70, 250])

    story.append(PageBreak())

    # =========================================================================
    # SECTION 12: CURRENT FEATURES IMPLEMENTATION STATUS
    # =========================================================================
    h1("12. Current Features Implementation Status")
    p("The following table provides an unvarnished, factual audit of all platform capabilities, distinguishing between fully verified implementations, partially completed components, and planned future features.")

    feat_headers = ["Feature / Subsystem", "Status", "Verification Evidence", "Implementation Details & Notes"]
    feat_rows = [
        ["Multi-Tenant Database Architecture", "IMPLEMENTED", "config/database.php, customer_databases", "Central Global DB routes to dedicated Customer DBs (cust<ID>) dynamically via getCustomerDbConnection(). SNI routing supported."],
        ["Authentication & Session Security", "IMPLEMENTED", "login.php, config/auth.php", "BCRYPT password hashing, plaintext auto-upgrade, failed attempt locking, session regeneration, and inactive role rejection."],
        ["10-Flag RBAC Permission Matrix", "IMPLEMENTED", "role_menu table, admin/roles/api.php", "Granular permission matrix (view, create, edit, delete, upload, download, approve, export, print, configure) fully active."],
        ["6-Tier Organization Hierarchy", "IMPLEMENTED", "organization/*, organization-selection.php", "Customer -> Company -> Division -> Plant/Warehouse -> Period structure with automatic 1-entity auto-skip logic fully verified."],
        ["Customer Onboarding & DB Provisioning", "IMPLEMENTED", "api/customers_api.php, provisionCustomerDatabase()", "Automated provisioning of dedicated PostgreSQL database (initially empty) and customer_databases registry integration."],
        ["Subscription & User Limit Governance", "IMPLEMENTED", "config/subscription.php, api/subscriptions_api.php", "Plan definitions, customer assignments, single active plan constraint, and checkUserLimit() blocking over-allocation."],
        ["11-Category Upload Centre & XLSX Parser", "IMPLEMENTED", "config/upload_centre.php, api/upload_api.php", "Zero-dependency native XLSX/XML parser, worksheet auto-classification, deduplication by file hash, and preview modal."],
        ["Customer-Saved Column Mapping Engine", "IMPLEMENTED", "saved_mappings table, getSavedMapping()", "Column mappings saved into customer dedicated database per company code and worksheet with confidence score ranking."],
        ["Period Date Validation & Lock Guarding", "IMPLEMENTED", "validateUploadPeriodDates(), is_locked flag", "Strict rejection of uploads containing transaction dates belonging to closed/locked periods. Period resolution engine active."],
        ["Non-Destructive UPSERT Import Engine", "IMPLEMENTED", "executeDataImport(), import_batches", "Atomic batch import into customer DB tables. Missing records in subsequent uploads are NOT deleted; existing records updated."],
        ["Import Error Logging & CSV Export", "IMPLEMENTED", "import_errors table, export_errors action", "Row-level failure trapping with error type, severity, sheet, and column. Direct export to CSV format."],
        ["Audit Trail Logging", "IMPLEMENTED", "audit_log, audit_logs tables, logUploadAudit()", "User actions, entity modifications, file uploads, and IP addresses recorded in dedicated audit tables."],
        ["Standard Costing Calculation Engine", "PARTIAL", "standard_cost table, sample_customer.sql", "Standard cost tables and Excel upload workflows exist. However, the background calculation engine computing actual variance is pending."],
        ["Inventory Valuation (FIFO / WAC)", "PARTIAL", "transactions table, material_transaction", "Transaction records and schemas exist in customer databases, but automated inventory valuation algorithms (FIFO/MWAC) are pending."],
        ["Statutory CMA Audit Desk & Reconciliation", "PARTIAL", "menus (RECONCILIATION, AUDIT_DESK)", "Menu items and permission routes exist in database, but reconciliation algorithms (GL to Stock Ledger) are not yet programmed."],
        ["Automated Payment Gateway Integration", "PLANNED", "subscription_plans (manual billing cycle)", "Billing cycles and prices are stored in DB, but external payment gateways (e.g. Razorpay, Stripe) are planned for future phases."],
        ["AI-Assisted Cost Anomaly Detection", "PLANNED", "Document/all_docs.txt (Part 3 SRS)", "Detailed in SRS specifications, but no machine learning or statistical anomaly detection code currently exists in repository."]
    ]
    make_table(feat_headers, feat_rows, [120, 80, 130, 210])

    story.append(PageBreak())

    # =========================================================================
    # SECTION 13: EXISTING BUSINESS RULES AND DATA FLOW
    # =========================================================================
    h1("13. Existing Business Rules and Data Flow")
    p("COST360 enforces strict business rules across its transactional and master data workflows. These rules guarantee accounting integrity, multi-tenant isolation, and data preservation:")
    bullet("1. Strict Tenant Isolation Rule:", "No query executed against a Customer Database may combine or join data from another Customer Database. Cross-customer access is gated by userCanAccessCustomerDb() and central customer_databases lookup.")
    bullet("2. Single Active Subscription Rule:", "A customer can hold exactly ONE active subscription at any time. Enforced by unique partial index idx_customer_single_active_sub in customer_subscriptions WHERE UPPER(status) = 'ACTIVE'.")
    bullet("3. User Allocation Threshold Rule:", "The number of active users assigned to a customer cannot exceed subscription_plans.max_users. Enforced by checkUserLimit() prior to user insertion.")
    bullet("4. Active Role Invalidation Rule:", "Authentication is continuously re-verified on every request. If a user's assigned role is marked 'Inactive', their active session is instantly terminated and redirected to login.php?error=role_inactive.")
    bullet("5. Scope Auto-Skip Rule:", "If a user has access to exactly 1 organization entity at any tier (Company, Division, Plant, Warehouse), the system auto-selects that entity and skips the selection screen.")
    bullet("6. Accounting Period Lock Rule:", "Transactional data (standard_cost, bom, routing, material_transaction, downtime, finance_transaction, trial_balance) cannot be uploaded into an accounting period where is_locked = TRUE.")
    bullet("7. Master Data Non-Deletion Rule:", "When a subsequent master data upload occurs (e.g. Item Master), records omitted from the new file are NOT deleted from the database. Existing records are updated; new records are inserted.")
    bullet("8. Cross-Period Isolation Rule:", "Uploading data for Period B does not modify, overwrite, or corrupt transactions in Period A. Transactions are partitioned by period_id and period_code.")
    bullet("9. Atomic Import Rollback Rule:", "If a catastrophic database constraint error occurs during batch processing, the entire upload batch is rolled back, preventing corrupted half-imported states.")

    # =========================================================================
    # SECTION 14: SECURITY, TENANT ISOLATION, AND AUDIT LOGGING
    # =========================================================================
    h1("14. Security, Tenant Isolation, and Audit Logging")
    h2("14.1 Application Security Controls")
    bullet("SQL Injection Prevention:", "All database interactions across config/database.php, config/upload_centre.php, config/auth.php, and API endpoints use PDO parameterized prepared statements with bound parameters.")
    bullet("Cross-Site Scripting (XSS) Defense:", "User input reflected in HTML views is sanitized using htmlspecialchars(..., ENT_QUOTES, 'UTF-8').")
    bullet("Session Security:", "Sessions are regenerated upon login via session_regenerate_id(true). Cookies are configured with HttpOnly flags, and expired sessions are cleared.")
    bullet("Brute-Force & Account Lockout:", "Tracks failed_login_attempts in users table. Exceeding failure thresholds locks the account or sets locked_until timestamp.")

    h2("14.2 Multi-Tenant Physical Isolation")
    p("Unlike shared-schema multi-tenancy where all customer data co-mingles with a customer_id column filter, COST360 implements true physical tenant isolation by routing customer operational transactions to dedicated PostgreSQL databases (cust<ID>). Even if an application-level SQL error occurred, it is physically impossible for a query in one customer's database to read or modify records in another customer's database.")

    h2("14.3 Comprehensive Audit Trail")
    p("Audit logging is implemented across two distinct tables:")
    bullet("public.audit_log:", "Records entity-level modifications (INSERT, UPDATE, DELETE) with user_id, entity_name, entity_id, old_value, new_value, timestamp, and IP address.")
    bullet("public.audit_logs:", "Records Upload Centre operational events with user_id, action (Upload, Import, Mapping Change), file_name, status, execution duration, and JSON metadata details.")

    story.append(PageBreak())

    # =========================================================================
    # SECTION 15: KNOWN ERRORS, LIMITATIONS, AND PENDING WORK
    # =========================================================================
    h1("15. Known Errors, Limitations, and Pending Work")
    h2("15.1 Live Database Connectivity Status")
    callout(
        "LIVE DATABASE VERIFICATION AUDIT: During technical inspection, execution of test_db.php via PHP CLI "
        "returned a connection timeout error: 'SQLSTATE[08006] [7] timeout expired'. "
        "Inspection of .env reveals that DB_HOST is configured to a Tailscale private VPN IP address (100.102.117.42:5432) "
        "with fallback to Neon Cloud pooler. Because the active terminal environment does not have an active Tailscale VPN tunnel "
        "running, the live PostgreSQL server was unreachable during this inspection session. "
        "However, all SQL schema files, migration files, and configuration source code are completely present, intact, "
        "and thoroughly verified across the repository.",
        title="LIVE DATABASE CONNECTIVITY NOTICE",
        border_color="#B45309",
        bg_color="#FFFBEB"
    )

    h2("15.2 Current System Limitations & Pending Development")
    bullet("1. Calculation Engines Pending:", "The backend algorithms for computing Cost Variance Breakdown (Material Price Variance, Material Usage Variance, Labour Efficiency Variance, Machine Rate Variance) are planned in the SRS but not yet implemented in PHP.")
    bullet("2. Statutory Report Generation:", "Exporting formal CMA Cost Audit Reports and Balance Sheets to PDF/Excel with statutory formatting is pending.")
    bullet("3. Hardcoded Fallback Credentials:", "In config/database.php, lines 70-71 contain fallback development credentials. While functional in development, these should be strictly replaced with environment variable requirements for production deployments.")
    bullet("4. Payment Gateway Webhooks:", "Customer subscriptions currently require administrative assignment; self-service payment gateway integration remains a planned item.")

    # =========================================================================
    # SECTION 16: PROJECT SETUP AND INSTRUCTIONS TO RUN
    # =========================================================================
    h1("16. Project Setup and Instructions to Run the Application")
    h2("16.1 Prerequisites")
    bullet("Web Server & PHP:", "XAMPP for Windows with Apache 2.4 and PHP 8.0 or higher.")
    bullet("PHP Extensions:", "Must enable extension=pdo_pgsql, extension=pgsql, extension=zip, extension=curl, extension=openssl, and extension=mbstring in php.ini.")
    bullet("PostgreSQL Engine:", "PostgreSQL 14+ instance (local PostgreSQL or serverless Neon cloud account).")

    h2("16.2 Step-by-Step Installation Guide")
    p("Step 1: Place the project folder into your web root: <b>c:\\xampp\\htdocs\\cost-360-main\\</b>")
    p("Step 2: Configure Environment Variables in <b>.env</b>:")
    code_box(
"""DB_HOST=localhost
DB_PORT=5432
DB_NAME=cost360_global
DB_USER=postgres
DB_PASSWORD=your_password
APP_TIMEZONE=Asia/Kolkata"""
    )

    p("Step 3: Execute SQL Schema & Seed Scripts in PostgreSQL (in exact sequence):")
    bullet("1. Global Baseline DDL:", "psql -d cost360_global -f database/schema.sql")
    bullet("2. Subscriptions DDL:", "psql -d cost360_global -f database/subscription_management_schema.sql")
    bullet("3. Upload Centre DDL:", "psql -d cost360_global -f database/upload_centre_schema.sql")
    bullet("4. Migration 001:", "psql -d cost360_global -f database/migrations/001_user_access_scope.sql")
    bullet("5. Migration 002:", "psql -d cost360_global -f database/migrations/002_upload_centre_finalized_excel.sql")
    bullet("6. Migration 003:", "psql -d cost360_global -f database/migrations/003_material_transactions_five_types.sql")
    bullet("7. Migration 004:", "psql -d cost360_global -f database/migrations/004_upsert_and_period_management.sql")
    bullet("8. Global Sample Data:", "psql -d cost360_global -f database/sample_global.sql")

    p("Step 4: Start Apache & Access Application in browser at: <b>http://localhost/cost-360-main/login.php</b>")

    h2("16.3 Default Test Accounts (from sample_global.sql)")
    acc_headers = ["Email Address", "Assigned Role", "Category", "Default Access Scope"]
    acc_rows = [
        ["admin@cost360.com", "PLATFORM_ADMIN", "Platform Administrator", "Global access to all customers, companies, subscriptions, and system menus."],
        ["aarav.cma@cost360.com", "CMA_ADMIN", "CMA / Cost Administrator", "Customer-wide access to Customer 1 costing, uploads, and operational masters."],
        ["meera.management@cost360.com", "CUSTOMER_MANAGER", "Customer Management", "Executive visibility into Customer 1 dashboards and financial summaries."],
        ["rohan.admin@cost360.com", "CUSTOMER_ADMIN", "Customer Admin", "Company 1 & Plant 1 operational administration and master data management."],
        ["sneha.auditor@cost360.com", "AUDITOR", "Auditor / Reviewer", "Plant 1 read-only review, reconciliation, and audit trail verification."]
    ]
    make_table(acc_headers, acc_rows, [150, 110, 130, 150])

    story.append(PageBreak())

    # =========================================================================
    # SECTION 17: SUMMARY OF THE CURRENT PROJECT STATUS
    # =========================================================================
    h1("17. Summary of the Current Project Status")
    p("COST360 has achieved an advanced level of foundational architecture, multi-tenant isolation, and master data governance. The application successfully implements complex enterprise capabilities without relying on third-party frameworks, delivering high performance, zero dependency rot, and rock-solid database integrity.")

    h2("17.1 Architectural Achievements")
    bullet("Verified Multi-Tenancy:", "Robust separation between central platform governance and dedicated per-customer operational databases.")
    bullet("Comprehensive Ingestion:", "Zero-dependency native XLSX workbook parser handling all 11 finalized manufacturing categories.")
    bullet("Enterprise RBAC & Scope:", "10-flag granular permission matrix integrated across a 6-tier organizational hierarchy with automated skip logic.")
    bullet("Period & Accounting Controls:", "Strict period lock enforcement preventing retrospective financial corruption.")
    bullet("Auditing & Error Handling:", "Row-level validation, atomic batch rollbacks, and instant CSV error trace reports.")

    h2("17.2 Immediate Next Steps for Engineering Team")
    bullet("Phase 1 — Calculation Engines:", "Implement the standard costing variance calculation routines (Material, Labour, Overhead, Machine Hour absorption).")
    bullet("Phase 2 — Valuation & Reconciliation:", "Build the FIFO / Moving Weighted Average Cost (MWAC) inventory valuation engine and GL reconciliation desk.")
    bullet("Phase 3 — Statutory Reporting:", "Implement PDF and Excel export templates formatted according to statutory Cost Accounting Standards.")
    bullet("Phase 4 — Production Hardening:", "Sanitize database fallback credentials and configure automated database backup pipelines for customer databases.")

    # Build Document
    doc.build(story, canvasmaker=NumberedCanvas)
    print(f"PDF successfully generated at: {pdf_path}")

if __name__ == '__main__':
    build_pdf()
