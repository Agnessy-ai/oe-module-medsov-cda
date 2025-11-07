## MedSovCDA Module — Clinical Document Interoperability
The MedSovCDA v1.0.0 module provides CDA R2 and C-CDA compliant document generation, parsing, validation, and secure archiving inside OpenEMR. It supports CCD, Encounter, and Discharge summaries, with vendor-safe narrative extensions, encryption at rest, and transmission integration.

Setup Summary
The MedSovCDA configuration has three key sections:

## Schema Paths
Point to CDA.xsd and CCD.xsd (CDA R2 and C-CDA schemas).
Default: interface/modules/custom_modules/oe-module-medsov-cda/schemas/
Ensure the XSD files are present; validation will fail if missing.

## Archive Settings
Location of the archive directory (default: archive/).
Option to enable AES-256-CBC + HMAC encryption at rest.
Encrypted documents are immutable; audit log records all activity.

## ACL Role Assignment
systemIntegrator → full rights (generate, parse, validate, transmit).
clinician → parse & view.
administrator → configure, archive, audit, validate.
Required Admin Setup

## The Primary CDA Admin Section must be validated:

Schema Files: Confirm that CDA.xsd and CCD.xsd paths are correct.
Encryption Key (optional): If enabling encryption, enter and validate a key.
If validation fails, reset to generate a new key.

## Archive Directory: Must be writable by PHP.
If any validation fails (missing schemas, invalid encryption key), an alert will be shown. Validation must pass before CDA generation works.

## CDA Document Workflow
Generate Document
Call generateDocument() with patient, provider, and section data.
Supported templates: CCD, ENCOUNTER, DISCHARGE.
Vendor narrative extensions can be safely added under “Vendor Extensions.”

## Validate Document
Automatic CDA R2 validation against schema.
Optional stricter C-CDA validation by specifying c_cda_ccd.
Validation errors are logged to the audit log.

## Archive Document
Original CDA XML stored in immutable archive.
Optional AES-256 encryption enabled in config.
Archive index JSON maintains metadata (patientId, hash, timestamp).

## Parse Document
Extract patient demographics, author, custodian, legal authenticator, and section entries.
Transmit Document
Handoff to MedSovTransmission interface (custom send/receive).
Transmissions are logged with direction (inbound/outbound).

## Duplicate Detection
Prevents saving CDA docs with identical patient + section fingerprint.

Test
use MedSov\CDA\MedSovCDA;

$cda = new MedSovCDA([
    'acl_role' => 'systemIntegrator',
    'encrypt_archive' => true,
    'encryption_key' => 'secretkey123'
]);

$xml = $cda->generateDocument(
    ['id' => '123', 'name' => 'John Doe', 'birthTime' => '19750215', 'gender' => 'M'],
    ['authorId' => 'clin01', 'authorName' => 'Dr. Smith', 'custodianName' => 'OpenEMR Clinic'],
    ['Problems' => [['code'=>'D123','displayName'=>'Hypertension','value'=>'active']]]
);

file_put_contents("test_cda.xml", $xml);

Audit and Logs

All events (generate, validate, archive, transmit, errors) are logged in audit.json.

Validation errors include schema line/column numbers.

Duplicates are flagged and rejected with an audit entry.