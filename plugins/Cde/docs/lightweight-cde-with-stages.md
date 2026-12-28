# Lightweight BIM CDE for Small Teams

## 1. Purpose

A self-hosted, document-centric Common Data Environment (CDE) for small architectural and engineering teams, external consultants and construction sites. The system builds on an existing Synology NAS rather than replacing established file management practices.

The objective is to make project information easy to exchange, review, authorize and retrieve, while ensuring that users can distinguish working information from authorized deliverables.

## 2. Design principles

- Windows Explorer for everyday internal work.
- Browser-based portal for external collaboration and formal information exchange.
- Mobile-first portal for construction personnel.
- Synology for centralized storage, permissions, snapshots and backups.
- PHP application for metadata, formal revisions, approvals and audit history.
- Open standards such as IFC and, later, BCF and IDS.
- Simple installation, minimal administration and no mandatory desktop application for external users.

## 3. System architecture

```mermaid
flowchart TD
    A[Internal office: Windows Explorer] -->|SMB| N[Synology NAS]
    A -->|HTTPS| C[PHP CDE portal]
    E[External engineers: browser] -->|HTTPS| C
    S[Construction site: mobile PWA] -->|HTTPS| C
    C --> D[(MariaDB)]
    C --> N
    N --> B[Snapshots and off-site backups]
```

The NAS stores ordinary project files. The database stores document identifiers, revision records, permissions, approvals, issues and audit events. The portal mediates access to protected information.

## 4. Project folder structure

```text
Projects/
  2026-001_Residential_Building/
    00_PROJECT/                 # Contracts, surveys, incoming references
    01_DPP/
      01_WIP/
      02_SHARED/
      03_PUBLISHED/
      04_ARCHIVE/
    02_DGD/                     # Same state folders
    03_PZI/
      01_WIP/
        ARC/
        STR/
        MEC/
        ELE/
      02_SHARED/
        ARC/
        STR/
        MEC/
        ELE/
      03_PUBLISHED/
      04_ARCHIVE/
    04_CONSTRUCTION/            # Photos, RFIs, changes, instructions
    05_PID/                     # Same state folders
    06_HANDOVER/                # Final packages, DZO, manuals
```

The structure is illustrative and should be configurable per project. Protected submission snapshots and historical revisions must not be writable by ordinary users.

## 5. Information management workflow

The system follows the principles of ISO 19650, without claiming full compliance solely through software.

| State | Purpose | Access |
|---|---|---|
| WIP | Discipline-specific development | Read/write by responsible team |
| Shared | Information authorized for coordination or another specified use | Read-only for authorized collaborators |
| Published | Information authorized for its specified purpose | Read-only for authorized recipients |
| Archive | Historical revisions and transaction records | Restricted read-only |

A contributor submits a stable copy of a document for review. The portal records its checksum and revision identity. An authorized reviewer approves or rejects that exact copy. Publication creates a protected issued revision and records the transaction. Rejected information returns for correction. Archiving occurs throughout the workflow.

A document may simultaneously have a working revision, a shared revision and a published revision. Editing the working file must never change previously issued content. Published information is not automatically suitable for construction: its permitted use must be explicit.

## 6. Internal office workflow

1. Architects and internal engineers work in their normal authoring applications using mapped SMB drives or suitable Synology Drive synchronization.
2. They save exchange files (IFC, PDF, DWG and other deliverables) in their discipline WIP folder.
3. The portal detects stable files or allows users to select them for submission.
4. A reviewer checks the protected submission through the portal.
5. The portal publishes the approved revision into the appropriate protected folder.
6. Authorized colleagues can immediately access issued files through Explorer or the portal.

Live Revit central models and Archicad Teamwork require their supported collaboration mechanisms; ordinary synchronization is not a substitute.

## 7. External consultants

External mechanical, structural and electrical engineers receive an email invitation to a specific project and discipline. Browser access is the default; no internal network access is required.

1. The engineer downloads authorized architectural reference files.
2. They develop their design locally using their existing software and infrastructure.
3. They upload exchange deliverables into their private discipline area.
4. They submit a revision for coordination or formal issue.
5. The designated reviewer checks the submission according to project responsibilities.
6. Once authorized, the deliverables appear in Shared or Published and are accessible to relevant participants.

Native authoring files and internal calculations can remain on the consultant's infrastructure unless their delivery is contractually required. Regular collaborators may optionally use restricted Synology Drive synchronization, with formal publication still performed through the portal.

## 8. Construction site portal

Provide a mobile-first web interface, optionally installable as a Progressive Web App (PWA). Site personnel should immediately see the latest revisions specifically authorized for construction.

### Essential capabilities

- Search drawings by number, title, discipline or location.
- View and zoom PDF drawings on phones and tablets.
- Download selected documents for offline use.
- Receive notifications when construction drawings change.
- Report site issues and requests for information (RFIs).
- Attach photographs and documents to issues.
- View issue assignments, responses and resolution status.

IFC viewing and drawing annotations are useful additions, but PDF access and revision reliability take priority.

### QR codes on drawings

A QR code identifies the exact issued drawing revision. Scanning it opens an authenticated revision record and checks whether the revision remains authorized for construction. If superseded, the portal displays a warning and links to the current authorized revision. QR codes must not bypass project permissions.

### Site issue example

A ventilation duct conflicts with a concrete beam. The site manager creates an issue, attaches a photograph, identifies the location and drawing revision, and assigns it to the mechanical engineer. The engineer coordinates a solution and submits revised information. The issue is resolved once the appropriate response or authorized revision is available. An issue comment is not itself authorization to change construction work.

### Offline operation

| Feature | Online | Offline |
|---|---|---|
| View downloaded PDFs | Yes | Yes |
| Verify current authorized revision | Yes | No |
| Capture photos and draft issues | Yes | Yes |
| Submit issues | Yes | Queued for reconnection |
| Receive new revisions | Yes | No |

Cached files must show the last successful verification time. The portal must never claim that an offline drawing is current without verification. Offline storage, synchronization conflicts and device security require testing.

## 9. Roles and permissions

| Role | Main responsibilities |
|---|---|
| Administrator | Manage system configuration and accounts |
| Project manager / coordinator | Manage membership, coordinate reviews and authorized publication |
| Contributor | Edit own WIP, submit revisions, respond to issues |
| Reviewer / authorizer | Review or authorize information within assigned responsibilities |
| Site user / viewer | Access permitted construction information and report issues |

Permissions are scoped by project, stage, discipline, information state and assigned responsibility. External participants cannot browse unrelated projects or other disciplines' private WIP. Reviewers receive access to specific submissions as needed. Only the application service account should routinely write to protected issue and archive folders.

## 10. Notifications and transmittals

Send email notifications for new shared information, revised references, review requests, approvals, rejections, issue assignments and new construction releases. Each notification links to the relevant authenticated record.

A transmittal records the exact revisions issued, purpose, sender, recipients and issue date. Important releases may require recorded acknowledgement. Receipt is distinct from approval or acceptance.

## 11. Proposed application modules

| Module | Scope |
|---|---|
| Projects | Project setup, stage templates, members, disciplines and permissions |
| Documents | File browser, metadata, revisions and search |
| Viewer | PDF preview and IFC visualization |
| Approvals | Submission, review, rejection, sharing and publication |
| Site issues | RFIs, photos, assignments and comments |
| History | Audit events, transmittals and acknowledgements |

## 12. Technology stack

| Component | Proposed technology |
|---|---|
| Storage | Synology NAS shared folders |
| Internal desktop access | SMB; optional Synology Drive |
| Backend | PHP / Laravel |
| UI | Filament or responsive Bootstrap-based interface |
| Database | MariaDB / MySQL |
| Hosting | Synology Web Station or Container Manager on supported hardware |
| PDF viewer | PDF.js |
| IFC viewer | That Open Engine / web-ifc |
| Mobile | Responsive web application; PWA extensions |
| File detection | Scheduled filesystem scanner |
| Remote access | Secured HTTPS reverse proxy |
| Backup | Synology snapshots, Hyper Backup and off-site copies |

Prefer standard filesystem access over proprietary NAS APIs where practical, so the application can eventually run on other Linux file servers.

## 13. Conceptual data model

| Table | Purpose |
|---|---|
| users | User accounts |
| projects | Project records |
| project_members | Membership, role and discipline |
| stage_templates | Configurable stage codes, names and default folder layouts |
| project_stages | Project ID, stage code, status, dates and ordering |
| stage_members | Stage ID, member ID, role and discipline |
| stage_deliverables | Stage ID, required deliverable, responsible member and deadline |
| document_relations | Source revision, target document and relationship type |
| construction_changes | Source PZI revision, issue, authorization and PID reference |
| folders | Project folder mapping |
| documents | Stable information container identities, project stage and discipline |
| revisions | Immutable file versions, paths, checksums and metadata |
| approvals | Revision-specific review and authorization decisions |
| comments | Document discussions |
| activity_logs | Auditable actions and state transitions |
| issues | Site problems and RFIs |
| issue_comments | Issue discussion |
| issue_attachments | Photos and supporting files |
| notifications | Notification records |
| transmittals | Formal information distributions, stage and purpose of issue |
| transmittal_items | Exact issued revisions |
| acknowledgements | Recorded receipt |

Each formal revision should include a stable document ID, revision identifier, filename, storage path, SHA-256 checksum, author, timestamps, state and suitability/purpose metadata. Approval decisions must reference the exact revision.

## 14. Security and reliability

- Never expose SMB or NAS administration directly to the internet.
- Use HTTPS, multi-factor authentication, least-privilege accounts and project-scoped authorization on every file request.
- Keep files outside the public web root; validate paths and uploads.
- Prevent direct SMB or Drive writes to protected Shared, Published and Archive areas.
- Detect incomplete uploads and files still being copied before capturing a submission.
- Reconcile renamed, moved and deleted WIP files without silently changing issued revision identities.
- Preserve protected revision contents and audit records independently of rolling Synology Drive history.
- Back up database and file storage consistently; test restoration and maintain off-site copies.
- Secure offline caches and account for access revocation on external devices.

## 15. Suggested implementation roadmap

### Phase 1 — Core CDE

Projects, configurable stages, stage membership, filesystem browser, protected revision capture, permissions, review and publication, PDF preview, external browser uploads, email notifications and audit history.

### Phase 2 — BIM and construction site

IFC viewer, mobile construction drawing register, site issues, photos, QR revision verification, transmittals and construction change tracking for PID.

### Phase 3 — Enhancements

Offline PWA caching and queued submissions, optional consultant desktop synchronization, BCF interoperability, IDS validation and information delivery planning.

Exclude advanced clash detection, cost management, construction scheduling and facility management from the initial product.

## 16. Project lifecycle

DPP → DGD → PZI → construction → PID → handover (configurable and potentially overlapping). Each documentation stage has its own WIP, Shared, Published and Archive workflow.

The same project record connects office staff, external engineers, site personnel and the investor throughout the lifecycle.

## 17. Assumptions and limitations

This is a conceptual product specification, not an implemented or tested application. The proposed architecture assumes a small team and an existing Synology installation. NAS model, DSM version, network configuration, identity management and available hosting packages must be verified before implementation. Permissions, file synchronization, large-file handling, offline behavior and backup recovery require practical testing. ISO 19650 compliance depends on project-specific information requirements, responsibilities and procedures, not just software features.

## 18. Summary

One PHP application, one database, one NAS and three ways of working: Windows Explorer for internal production, a browser for external information exchange, and a mobile portal for construction. The product should preserve existing working habits while making formal information exchange reliable and traceable.

## 19. Proposed application screens

The following wireframes are illustrative, not implemented screens. They are embedded as plain-text diagrams so that this Markdown document remains self-contained and renders on GitHub without external image assets.

### 19.1 Office — document register

```text
+-----------------------------------------------------------------------+
| CDE   Residential building / 2026-001                   User   Alerts |
+-----------------------------------------------------------------------+
| Overview | Documents | Models | Approvals | Issues | History | Team   |
+-----------------------------------------------------------------------+
| WIP: 24       Shared: 12       Published: 8       In review: 3        |
| Stage: PZI   Search...    Discipline: All       State: All            |
|                                             [Submit for review]       |
+---------------------------+----------+-------------+------------------+
| Document                  | Revision | State       | Action           |
| Architecture.ifc          | P04      | Shared      | View model       |
| Ground floor.pdf          | C02      | Published   | View PDF         |
| Structure.ifc             | P02      | WIP         | Submit           |
| Sections.pdf              | P04      | In review   | Review           |
+---------------------------+----------+-------------+------------------+
| Selected: Architecture.ifc   [History] [Download] [Open model]         |
+-----------------------------------------------------------------------+
```

### 19.2 Windows Explorer — internal project storage

```text
+------------------------------------------------------------+
| File Explorer   P:\Projects\2026-001\03_PZI\               |
+------------------------------------+-----------------------+
| Folder                             | Access                |
| 01_WIP                             | Own team: read/write  |
|   ARC                              | Read/write            |
|   MEC                              | Restricted            |
| 02_SHARED                          | Read only             |
| 03_PUBLISHED                       | Read only             |
| 04_ARCHIVE                         | Restricted            |
+------------------------------------+-----------------------+
```

### 19.3 External engineer — collaboration portal

```text
+----------------------------------------------------------------+
| CDE / Residential building       Mechanical engineer    Alerts |
+----------------------------------------------------------------+
| Incoming information             | My deliverables             |
| Architecture.ifc  P04  [Download]| Ventilation.ifc P02  WIP     |
| Floor plans.pdf   P03  [Download]| Heating.pdf     P01  Review  |
| Sections.dwg      P02  [Download]| Plumbing.dwg    P03  Shared  |
|                                  | [Upload] [Submit for review]|
+----------------------------------+-----------------------------+
| Recent update: Architecture P04 — revised technical shafts    |
| [View changes / revision history]                              |
+----------------------------------------------------------------+
```

### 19.4 Review and approval — exact revision

```text
+----------------------------------------------------------------+
| Review: Ground floor.pdf / P05                                  |
+--------------------------------------+-------------------------+
| PDF preview                          | Submitted by: Architect |
|                                      | State: In review        |
|       +-----------+--------+         | Purpose: Coordination   |
|       |           |        |         | Revision: P05           |
|       |           +--------+         | [Download exact file]   |
|       |                    |         |                         |
|       +--------------------+         | Review comment:         |
|                                      | _______________________ |
| [Zoom] [Page 1/3]                    | [Reject] [Approve share]|
+--------------------------------------+-------------------------+
```

Publication for construction is a separate authorized action; approval for sharing does not automatically authorize construction.

### 19.5 BIM viewer — coordination

```text
+----------------------------------------------------------------+
| Models / Residential building         [Federate] [Section]     |
+-------------------+---------------------------+----------------+
| Models            | 3D viewport               | Properties     |
| [x] ARC / P04     |         ______            | IFC class      |
| [x] STR / P02     |        /_____/|           | GlobalId       |
| [x] MEC / P03     |       |     | |           | Discipline     |
|                   |       |_____|/            | Revision       |
| [Fit all]         |                           | [Create issue] |
+-------------------+---------------------------+----------------+
```

### 19.6 Construction site — mobile home

```text
+--------------------------------+
| Site CDE                 Alerts|
| Residential building           |
| Online / last checked 09:41    |
+---------------+----------------+
| Drawings      | BIM models     |
| 42 documents  | 3 models       |
+---------------+----------------+
| Site issues   | Site photos    |
| 5 open        | 128 photos     |
+---------------+----------------+
| Latest construction drawings   |
| Ground floor         C04    >  |
| Ventilation layout   C02    >  |
| Foundation plan      C03    >  |
|                                |
| [ + Report site issue ]        |
+--------------------------------+
| Home   Files   Issues  Profile |
+--------------------------------+
```

### 19.7 Construction site — QR revision verification

```text
+--------------------------------+
| Drawing verification           |
+--------------------------------+
| A-101 / Ground floor           |
|                                |
| WARNING: SUPERSEDED             |
| Printed revision: C03          |
| Authorized revision: C04       |
| Verified online: 09:41         |
|                                |
| [Open current drawing]         |
| [View revision history]        |
+--------------------------------+
```

If offline, replace the verification result with an explicit warning that current authorization cannot be checked.

### 19.8 Construction site — issue / RFI

```text
+--------------------------------+
| Issue #024              OPEN   |
| Duct conflicts with beam       |
+--------------------------------+
| [Site photo attachment]        |
| Location: Level 1 / Room 105   |
| Drawing: M-102 / C02           |
| Assigned: Mechanical engineer  |
| Priority: High                 |
+--------------------------------+
| Site manager: Please review    |
| the duct route.                |
| Engineer: Revised solution     |
| will be coordinated.           |
|                                |
| [Add comment] [Attach photo]   |
+--------------------------------+
```

### 19.9 Notification email

```text
+------------------------------------------------------+
| Subject: New architectural model available           |
| Project: Residential building / 2026-001            |
| Architecture.ifc: P03 -> P04                         |
| Shared by: Lead architect                            |
| Updated ceiling heights and technical shafts.        |
| [View document in CDE]                               |
+------------------------------------------------------+
```


## 20. Slovenian project stages and information management

### 20.1 Stage definitions

Project stages define what documentation is being produced; CDE states define how a specific revision may be used. They are independent. The same document workflow is reused across all stages.

| Stage | Slovenian designation | Typical purpose |
|---|---|---|
| DPP | Dokumentacija za pridobitev projektnih in drugih pogojev | Obtain project and other conditions |
| DGD | Dokumentacija za pridobitev mnenj in gradbenega dovoljenja | Obtain opinions and building permit |
| PZI | Projektna dokumentacija za izvedbo gradnje | Construction design documentation |
| PID | Projektna dokumentacija izvedenih del | As-built documentation, occupancy permit and handover |

DPP is not necessary in every project. DPP and DGD are generally consolidated documentation; PZI and PID include discipline-specific plans as applicable. Optional templates may include IDZ, IDP, PZR, PZO and DL. Construction and handover are activity areas, not additional statutory documentation types. Confirm applicable Slovenian requirements for each project; see [PIS](https://pis.eprostor.gov.si/).

### 20.2 Independent lifecycles

```mermaid
flowchart TD
    P[Project] --> DPP[DPP]
    P --> DGD[DGD]
    P --> PZI[PZI]
    P --> PID[PID]
    DPP --> W[WIP]
    DGD --> W
    PZI --> W
    PID --> W
    W -->|Review and approve| S[Shared]
    S -->|Authorize for specified purpose| U[Published]
    S -->|Corrections| W
    W -. History .-> A[Archive]
    S -. History .-> A
    U -. History .-> A
```

The diagram represents a separate workflow instance for each stage, not a common pool of revisions. Stage status is Planned, Active, On hold or Completed. Multiple stages can be active concurrently. Completing a stage neither publishes its documents nor implies that a permit has been granted.

| Stage | Shared for | Published for |
|---|---|---|
| DPP | Coordination | Obtaining conditions |
| DGD | Design coordination and review | Opinions and permit application |
| PZI | Multidisciplinary coordination | Construction, tender or another explicit purpose |
| PID | As-built verification | Occupancy permit and handover |

Record purpose of issue and suitability separately from information state. Published DGD is not authorized construction information; neither is PZI issued only for tendering.

### 20.3 Stage transitions and document identity

The project manager can create a new stage from a template and selectively carry forward information from earlier stages:

- Copy as new WIP: create a new stage-specific document and record its source revision. Do not overwrite or move the original.
- Link as reference: retain an exact protected revision of permits, surveys, conditions or other authoritative inputs.
- Preserve stage-specific revision histories and explicit source relationships. Allow a stage to start before its predecessor is completed.

Example configurable identifiers:

```text
2026-001-DGD-ARC-A101.pdf
2026-001-PZI-ARC-A101.pdf
2026-001-PID-ARC-A101.pdf
```

| Document | Stage | Revision | State |
|---|---|---|---|
| A101 Ground floor | DGD | 03 | Published |
| A101 Ground floor | PZI | 05 | Published for construction |
| A101 Ground floor | PZI | 06 | WIP |
| A101 Ground floor | PID | 01 | WIP |

This naming convention is proposed, not mandated by ISO 19650 or Slovenian law. Keep document IDs stable when files are renamed. The current authorized revision is independent of the newest WIP revision.

### 20.4 Stage permissions

| Participant | DPP | DGD | PZI | Construction | PID |
|---|---|---|---|---|---|
| Lead architect | Manage | Manage | Manage | Manage | Manage |
| Mechanical engineer | None | Reference | Contribute | Respond | Contribute |
| Structural engineer | None | Contribute | Contribute | Respond | Contribute |
| Investor | Issued | Issued | Issued | View | Issued |
| Contractor | None | Reference | Authorized construction | Contribute | Assigned inputs |
| Site supervisor | None | Reference | Authorized construction | Contribute | Review |

Illustrative defaults only. All access requires explicit authorization; contributors edit only their own discipline WIP. Reviewers see submitted snapshots, not unrestricted WIP. Apply equivalent restrictions to SMB, Drive and web access; the application service account controls protected folders.

### 20.5 Construction and PID

The site portal defaults to the latest PZI revisions explicitly authorized for construction. It also exposes relevant authorized permits and reference documents. Every RFI or construction change links to the exact source PZI revision, location, photos, responsible person and decision history. A reported change is not automatically authorized.

```mermaid
flowchart TD
    P[Authorized PZI] --> C[Construction]
    C --> R[RFIs, photos and change records]
    R --> V[Review and authorize changes]
    V --> N[PID WIP: reflect actual works]
    P --> N
    N --> A[Verify and authorize PID]
    A --> H[Handover: PID, DZO, manuals, warranties, certificates]
```

Collect as-built evidence continuously rather than reconstructing changes at the end. Preserve the issued PZI and all superseded revisions. Handover transmittals identify exact authorized files and recipients.

### 20.6 Data model and implementation rules

The stage-related tables in section 13 extend the existing schema; reuse `revisions` rather than introducing a duplicate `document_revisions` table. Each document belongs to a project stage and discipline. Revisions inherit that identity, but have independent state, suitability, checksum and authorization history. Transmittals identify a stage, purpose and exact revisions. Cross-stage references retain source revision IDs. Validate that stage membership belongs to the same project and enforce permissions on every file request.

The hierarchy is Project > Stage > Discipline > Document > Revision > Information state. Stage templates configure folder layouts, disciplines, deliverables and default permissions. A single document and approval engine serves every stage.

## 21. Additional stage-aware screens

### 21.1 Project dashboard and stage selector

```text
+------------------------------------------------------------------+
| CDE / 2026-001 Residential building                              |
| [DPP] [DGD] [PZI*] [Construction] [PID] [Handover]                 |
| Completed  Completed  Active       Active         Planned         |
+------------------------------------------------------------------+
| PZI documents     Discipline: All    State: All   [Search]        |
| Document             Rev   State       Purpose                   |
| Architecture.ifc     P04   Shared      Coordination              |
| Ground floor.pdf     C03   Published   Construction              |
| Ventilation.ifc      P02   WIP         Internal                  |
| Electrical.pdf       P01   WIP         In review                 |
+------------------------------------------------------------------+
```

Keep the stage selector available in documents, models, approvals and transmittals.

### 21.2 Create next stage

```text
+-------------------------------------------------------+
| Create PZI stage           Source: DGD                |
| [x] Architectural model    Copy as new WIP             |
| [x] Site plan              Copy as new WIP             |
| [ ] Technical report       Copy as new WIP             |
| [x] Project conditions     Link protected reference   |
| [x] Building permit        Link protected reference   |
| [x] Structural concept     Copy as new WIP             |
|                                                       |
| [Cancel]                         [Create stage]       |
+-------------------------------------------------------+
```

### 21.3 Stage template configuration

```text
+-------------------------------------------------------+
| New project / Select stages                           |
| [ ] IDZ   Concept design                              |
| [x] DPP   Project conditions                          |
| [ ] IDP   Preliminary design                          |
| [x] DGD   Building permit documentation                |
| [ ] PZR   Tender documentation                        |
| [x] PZI   Construction documentation                  |
| [x] CON   Construction activity                       |
| [x] PID   As-built documentation                      |
| [x] HO    Handover                                    |
| [Configure disciplines] [Preview folders] [Create]    |
+-------------------------------------------------------+
```

### 21.4 Construction site stage-aware home

```text
+----------------------------------+
| Site CDE / Residential building  |
| Construction phase               |
|                                  |
| PZI - Construction drawings      |
| Latest authorized revisions      |
|                                  |
| DGD - Permit references           |
| Site issues and RFIs      5 open |
| Construction changes     3 open |
| As-built records / PID inputs    |
|                                  |
| [Report construction change]     |
+----------------------------------+
```

### 21.5 PZI to PID change register

```text
+------------------------------------------------------------------+
| PID preparation / Construction change register                   |
| Change   Source PZI   Decision      PID target       Status      |
| CH-024   M102/C02     Authorized    PID-M102         To update   |
| CH-025   A101/C04     Pending       PID-A101         Await review|
| CH-026   S201/C03     Authorized    PID-S201         Verified    |
| [View evidence] [Link PID revision] [Export register]            |
+------------------------------------------------------------------+
```

All wireframes and stage defaults are conceptual. Verify statutory documentation requirements, contractual responsibilities and actual Synology permissions before implementation.
