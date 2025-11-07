<?php
/**
 * MedSovCDA v1.0.0 — Clinical Document Interoperability
 */

declare(strict_types=1);

namespace MedSov\CDA;

use DOMDocument;
use DOMElement;
use Throwable;


// You can define your own exception class elsewhere if preferred
class MedSovCDAException extends \RuntimeException {}

/**
 * Stub interface for transmission dependency to keep this file self-contained.
 */
interface MedSovTransmission
{
    /** Send a file path and options to remote endpoint */
    public function send(string $filePath, array $options = []): bool;
    /** Receive and return raw XML string (optional) */
    public function receive(array $options = []): ?string;
}

class MedSovCDA
{
    /** @var array<string,mixed> */
    protected array $config = [];
    /** @var array<int,array<string,mixed>> */
    protected array $lastValidationErrors = [];
    protected string $archiveIndexPath;
    protected string $auditLogPath;

    /** Optional callbacks */
    protected $onImportCallback = null;   // function(array $parsed)
    protected $onGenerateCallback = null; // function(array $meta)

    /** Allowed vendor fields to embed (as narrative-safe content) */
    protected array $vendorWhitelist = ['hospitalName', 'customSection', 'customField'];

    /** Role → allowed actions */
    protected array $aclRoles = [
        'systemIntegrator' => ['generate', 'parse', 'validate', 'archive', 'applyVendorTemplate', 'configure', 'transmit'],
        'clinician'        => ['parse', 'view'],
        'administrator'    => ['configure', 'archive', 'audit', 'validate'],
    ];

    /** Map section titles to LOINC section codes (C-CDA) */
    protected array $sectionCodeMap = [
        'Problems'     => ['code'=>'11450-4','display'=>'Problem List','cs'=>'2.16.840.1.113883.6.1'],
        'Allergies'    => ['code'=>'48765-2','display'=>'Allergies','cs'=>'2.16.840.1.113883.6.1'],
        'Medications'  => ['code'=>'10160-0','display'=>'Medication List','cs'=>'2.16.840.1.113883.6.1'],
        'Procedures'   => ['code'=>'47519-4','display'=>'History of Procedures','cs'=>'2.16.840.1.113883.6.1'],
        'Results'      => ['code'=>'30954-2','display'=>'Results','cs'=>'2.16.840.1.113883.6.1'],
        'Encounters'   => ['code'=>'46240-8','display'=>'Encounters','cs'=>'2.16.840.1.113883.6.1'],
        'Vital Signs'  => ['code'=>'8716-3','display'=>'Vital Signs','cs'=>'2.16.840.1.113883.6.1'],
        'Plan of Care' => ['code'=>'18776-5','display'=>'Plan of Care','cs'=>'2.16.840.1.113883.6.1'],
    ];

    public function __construct(array $config = [])
    {
        $defaults = [
            // Master schemas: ensure these XSDs are present on disk
            'schema_paths' => [
                'cda_r2_master' => __DIR__ . '/../schemas/infrastructure/cda/CDA.xsd',
                'c_cda_ccd'     => __DIR__ . '/../schemas/infrastructure/cda/CCD.xsd',
            ],

            // Header defaults required by CDA R2
            'header' => [
                'realmCode'            => 'US',
                'typeId_root'          => '2.16.840.1.113883.1.3',
                'typeId_extension'     => 'POCD_HD000040',
                'confidentialityCode'  => 'N', // Normal
                'confidentialityCodeSystem' => '2.16.840.1.113883.5.25',
                'languageCode'         => 'en-US',
                // templateIds per document type (override per generate call as needed)
                'templateIds' => [
                    'CCD'        => [
                        '2.16.840.1.113883.10.20.22.1.2', // CCD
                        '2.16.840.1.113883.10.20.22.1.1', // US Realm Header
                    ],
                    'ENCOUNTER'  => [ '2.16.840.1.113883.10.20.22.1.3' ],
                    'DISCHARGE'  => [ '2.16.840.1.113883.10.20.22.1.8' ],
                ],
            ],
            'archive_dir'       => __DIR__ . '/archive',
            'encrypt_archive'   => false,
            'encryption_method' => 'AES-256-CBC', // AES-256-CBC + HMAC (encrypt-then-MAC)
            'encryption_key'    => null,
            'acl_role'          => 'systemIntegrator',
            // Date/time utility hook; callable($format) → string
            'datetime_fn'       => null,
            // Optional schemaLocation override
            'schema_location'   => 'urn:hl7-org:v3 ../schemas/infrastructure/cda/CDA.xsd',
        ];

        $this->config = array_replace_recursive($defaults, $config);
        $this->archiveIndexPath = rtrim($this->config['archive_dir'], DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'archive_index.json';
        $this->auditLogPath     = rtrim($this->config['archive_dir'], DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'audit.json';

        $this->ensureArchiveDir();
        $this->enforceACL();
    }

    // ================================================================
    // Public API — Document Generation (document-level)
    // ================================================================

    /**
     * Generate a CDA XML document string.
     * @param array $patientData   {id, name, birthTime (YYYYMMDD), gender, identifiers[], address[], telecom[]}
     * @param array $providerData  {authorId, authorName, custodianName, legalAuthenticatorName}
     * @param array $medsovData    Map of sections → entries with codes/values/narrative
     * @param array $vendorProfile  Whitelisted fields for vendor-specific narrative
     * @param string $templateType  CCD|DISCHARGE|ENCOUNTER
     */
    public function generateDocument(
        array $patientData,
        array $providerData = [],
        array $medsovData = [],
        array $vendorProfile = [],
        string $templateType = 'CCD'
    ): string {
        $this->checkACL('generate');

        $uuid      = $this->generateUUID();
        $timestamp = $this->createTimestamp();

        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;

        // Root element with namespace
        $root = $doc->createElementNS('urn:hl7-org:v3', 'ClinicalDocument');

        // Adding namespace declarations
        $root->setAttribute('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');

        // IMPORTANT: map namespace → schema file (can be overridden via config)
        $root->setAttribute('xsi:schemaLocation', (string)$this->config['schema_location']);

        $doc->appendChild($root);

        // CDA Header
        $this->buildHeader($doc, $root, $uuid, $timestamp, $patientData, $providerData, $templateType);

        // CDA Body: structured sections; enforce presence of narrative & coded entries
        $components = $this->mapMedsovDataToSections($medsovData, $templateType);
        foreach ($components as $sectionData) {
            $this->addSection($doc, $root, $sectionData);
        }

        // Apply safe vendor narrative additions (won't break schema)
        $xml = $doc->saveXML() ?: '';
        if (!empty($vendorProfile)) {
            $xml = $this->applyVendorTemplate($xml, $vendorProfile);
        }

        // Duplicate detection (by patient + content hash of sections/vendorProfile/templateType)
        $dupFingerprint = [
            'patientId'    => $patientData['id'] ?? null,
            'sections'     => $medsovData,
            'vendor'       => $vendorProfile,
            'templateType' => $templateType,
        ];
        if ($this->checkDuplicate($patientData['id'] ?? null, json_encode($dupFingerprint))) {
            $this->logAudit('duplicate_rejected', [
                'patientId' => $patientData['id'] ?? null,
                'timestamp' => $this->createTimestamp(),
                'reason'    => 'Duplicate CDA document (content fingerprint)',
            ]);
            throw new MedSovCDAException("Duplicate CDA document detected for patient ID " . ($patientData['id'] ?? 'UNKNOWN'));
        }

        // Validate (CDA R2). If we want C-CDA level validation, we call validateDocument with 'c_cda_ccd'
        if (!$this->validateDocument($xml, 'cda_r2_master')) {
            $this->logAudit('validation_errors', [
                'docId'   => $uuid,
                'errors'  => $this->getLastValidationErrors(),
                'phase'   => 'post-generate',
                'time'    => $this->createTimestamp(),
            ]);
            throw new MedSovCDAException('Generated document failed CDA schema validation. See audit log.');
        }

        // Archive immutable original (optionally encrypted)
        $this->saveOriginalDocument($xml, $this->config['archive_dir'], $uuid, $patientData['id'] ?? null);

        // Optional callback
        if (is_callable($this->onGenerateCallback)) {
            ($this->onGenerateCallback)([
                'docId'     => $uuid,
                'patientId' => $patientData['id'] ?? null,
                'timestamp' => $timestamp,
                'type'      => $templateType,
            ]);
        }

        return $xml;
    }

    // ================================================================
    // Public API — Section-level convenience
    // ================================================================

    /** Create a section array with narrative text + coded entries */
    public function generateSection(string $title, array $entries = [], string $narrative = ''): array
    {
        // Each entry can be: [ code, codeSystem, codeSystemName, displayName, value, unit ]
        return [
            'title'   => $title,
            'text'    => $narrative,
            'entries' => array_map(static function (array $e): array {
                return [
                    'code'           => $e['code']           ?? null,
                    'codeSystem'     => $e['codeSystem']     ?? null,
                    'codeSystemName' => $e['codeSystemName'] ?? null,
                    'displayName'    => $e['displayName']    ?? null,
                    'value'          => $e['value']          ?? null,
                    'unit'           => $e['unit']           ?? null,
                ];
            }, $entries),
        ];
    }

    /** Parse a section by title into structured entries */
    public function parseSection(string $xmlString, string $sectionTitle): array
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadXML($xmlString);
        libxml_clear_errors();

        $found = [];
        foreach ($dom->getElementsByTagName('section') as $section) {
            $titleNode = $section->getElementsByTagName('title')->item(0);
            if ($titleNode && trim($titleNode->textContent) === $sectionTitle) {
                // narrative
                $textNode = $section->getElementsByTagName('text')->item(0);
                $entries = [];
                foreach ($section->getElementsByTagName('entry') as $entry) {
                    $obs = $entry->getElementsByTagName('observation')->item(0);
                    if (!$obs) { continue; }
                    $code = $obs->getElementsByTagName('code')->item(0);
                    $val  = $obs->getElementsByTagName('value')->item(0);
                    $entries[] = [
                        'code'           => $code?->getAttribute('code') ?: null,
                        'codeSystem'     => $code?->getAttribute('codeSystem') ?: null,
                        'codeSystemName' => $code?->getAttribute('codeSystemName') ?: null,
                        'displayName'    => $code?->getAttribute('displayName') ?: null,
                        'value'          => $val?->getAttribute('value') ?: ($val?->textContent ?: null),
                        'unit'           => $val?->getAttribute('unit') ?: null,
                    ];
                }
                $found[] = [
                    'title'   => $sectionTitle,
                    'text'    => $textNode?->textContent ?? '',
                    'entries' => $entries,
                ];
            }
        }
        return $found;
    }

    // ================================================================
    // Public API — Parsing & Validation
    // ================================================================

    /** Parse minimal header details & recordTarget */
    public function parseDocument(string $xmlString): array
    {
        $this->checkACL('parse');

        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadXML($xmlString);
        $errors = libxml_get_errors();
        libxml_clear_errors();

        if (!empty($errors)) {
            $this->lastValidationErrors = $errors;
            return [];
        }

        $out = [
            'id'                => null,
            'effectiveTime'     => null,
            'confidentiality'   => null,
            'languageCode'      => null,
            'patient'           => [],
            'author'            => [],
            'custodian'         => [],
            'legalAuthenticator'=> [],
        ];

        $id = $dom->getElementsByTagName('id')->item(0);
        if ($id) { $out['id'] = [ 'root' => $id->getAttribute('root'), 'extension' => $id->getAttribute('extension') ]; }

        $effective = $dom->getElementsByTagName('effectiveTime')->item(0);
        if ($effective) { $out['effectiveTime'] = $effective->getAttribute('value'); }

        $conf = $dom->getElementsByTagName('confidentialityCode')->item(0);
        if ($conf) {
            $out['confidentiality'] = [
                'code'       => $conf->getAttribute('code'),
                'codeSystem' => $conf->getAttribute('codeSystem'),
            ];
        }

        $lang = $dom->getElementsByTagName('languageCode')->item(0);
        if ($lang) { $out['languageCode'] = $lang->getAttribute('code'); }

        // Patient minimal extraction
        foreach ($dom->getElementsByTagName('recordTarget') as $rt) {
            $patientRole = $rt->getElementsByTagName('patientRole')->item(0);
            if (!$patientRole) { continue; }
            $pid = $patientRole->getElementsByTagName('id')->item(0);
            $patient = $patientRole->getElementsByTagName('patient')->item(0);
            $nameNode = $patient?->getElementsByTagName('name')->item(0);
            $out['patient'] = [
                'id'   => $pid?->getAttribute('extension') ?: null,
                'name' => $nameNode?->textContent ?: null,
            ];
        }

        // Author
        $author = $dom->getElementsByTagName('author')->item(0);
        if ($author) {
            $aid = $author->getElementsByTagName('id')->item(0)?->getAttribute('extension') ?: null;
            $aname = $author->getElementsByTagName('name')->item(0)?->textContent ?: null;
            $out['author'] = ['id' => $aid, 'name' => $aname];
        }

        // Custodian
        $custodian = $dom->getElementsByTagName('custodian')->item(0);
        if ($custodian) {
            $cname = $custodian->getElementsByTagName('name')->item(0)?->textContent ?: null;
            $out['custodian'] = ['name' => $cname];
        }

        // Legal Authenticator
        $legal = $dom->getElementsByTagName('legalAuthenticator')->item(0);
        if ($legal) {
            $lname = $legal->getElementsByTagName('name')->item(0)?->textContent ?: null;
            $out['legalAuthenticator'] = ['name' => $lname];
        }

        // Notify import
        if (is_callable($this->onImportCallback)) {
            ($this->onImportCallback)($out);
        }

        return $out;
    }

    /** Validate against configured XSD which is master CDA   (or CCD) */
    public function validateDocument(string $xmlString, string $schemaKey = 'cda_r2_master'): bool
    {
        $this->checkACL('validate');

        $paths = $this->config['schema_paths'] ?? [];
        if (!isset($paths[$schemaKey])) {
            throw new MedSovCDAException("No schema path defined for '$schemaKey'");
        }
        $schemaPath = $paths[$schemaKey];
        if (!is_file($schemaPath)) {
            throw new MedSovCDAException("Schema file not found: $schemaPath");
        }

        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xmlString);
        if (!$loaded) {
            $this->lastValidationErrors = libxml_get_errors();
            libxml_clear_errors();
            return false;
        }

        $ok = @$dom->schemaValidate($schemaPath);
        if (!$ok) {
            $this->lastValidationErrors = libxml_get_errors();
            libxml_clear_errors();
        } else {
            $this->lastValidationErrors = [];
        }
        return $ok;
    }

    /** Get last libxml errors (array of objects → convert in your UI) */
    public function getLastValidationErrors(): array
    {
        // Normalize into arrays for easier JSON
        return array_map(static function ($e) {
            return [
                'level'   => $e->level ?? null,
                'code'    => $e->code ?? null,
                'message' => trim($e->message ?? ''),
                'file'    => $e->file ?? null,
                'line'    => $e->line ?? null,
                'column'  => $e->column ?? null,
            ];
        }, $this->lastValidationErrors);
    }

    // ================================================================
    // Public API — Transmission integration
    // ================================================================

    /** Handoff archived doc to transmission layer */
    public function transmitDocument(string $docId, MedSovTransmission $transmission, array $options = []): bool
    {
        $this->checkACL('transmit');
        $index = $this->readJson($this->archiveIndexPath);
        if (!isset($index[$docId])) { return false; }
        $filePath = $index[$docId]['file'] ?? '';
        $ok = false;
        try {
            $ok = $transmission->send($filePath, $options);
            $this->logAudit($docId, [
                'action'      => 'transmit',
                'direction'   => 'outbound',
                'destination' => $options['destination'] ?? null,
                'timestamp'   => $this->createTimestamp(),
            ]);
        } catch (Throwable $t) {
            $this->logAudit($docId, [
                'action'    => 'transmit_error',
                'message'   => $t->getMessage(),
                'timestamp' => $this->createTimestamp(),
            ]);
            return false;
        }
        return $ok;
    }

    /** Receive raw CDA via transmission and immediately parse+archive */
    public function receiveAndArchive(MedSovTransmission $transmission, array $options = []): ?string
    {
        $this->checkACL('archive');

        $raw = $transmission->receive($options);
        if ($raw === null) { return null; }

        // Validate inbound
        $valid = $this->validateDocument($raw, 'cda_r2_master');
        if (!$valid) {
            $this->logAudit('inbound_validation_errors', [
                'direction' => 'inbound',
                'source'    => $options['source'] ?? null,
                'errors'    => $this->getLastValidationErrors(),
                'timestamp' => $this->createTimestamp(),
            ]);
        }

        // Assign a doc id for archive
        $uuid = $this->generateUUID();
        $this->saveOriginalDocument($raw, $this->config['archive_dir'], $uuid, null);
        $this->logAudit($uuid, [
            'action'    => 'receive',
            'direction' => 'inbound',
            'source'    => $options['source'] ?? null,
            'timestamp' => $this->createTimestamp(),
        ]);
        return $raw;
    }

    // ================================================================
    // ACL
    // ================================================================

    protected function enforceACL(): void
    {
        $role = $this->config['acl_role'] ?? 'systemIntegrator';
        if (!isset($this->aclRoles[$role])) {
            throw new MedSovCDAException("ACL violation: role '$role' not recognized");
        }
    }

    protected function checkACL(string $action): void
    {
        $role = $this->config['acl_role'] ?? 'systemIntegrator';
        $allowed = $this->aclRoles[$role] ?? [];
        if (!in_array($action, $allowed, true)) {
            throw new MedSovCDAException("ACL violation: role '$role' cannot perform '$action'");
        }
    }

    // ================================================================
    // Archive, Audit, Duplicates
    // ================================================================

    protected function ensureArchiveDir(): void
    {
        if (!is_dir($this->config['archive_dir'])) {
            @mkdir($this->config['archive_dir'], 0755, true);
        }
        if (!is_file($this->archiveIndexPath)) {
            file_put_contents($this->archiveIndexPath, json_encode([]));
        }
        if (!is_file($this->auditLogPath)) {
            file_put_contents($this->auditLogPath, json_encode([]));
        }
    }

    protected function saveOriginalDocument(string $xmlString, string $archiveDir, string $docId, ?string $patientId = null): void
    {
        $this->checkACL('archive');

        $fileName = rtrim($archiveDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $docId . '.xml';
        $payload = $xmlString;

        if ($this->config['encrypt_archive'] && $this->config['encryption_key']) {
            // AES-256-CBC + HMAC (Encrypt-then-MAC)
            $ivlen  = (int) openssl_cipher_iv_length($this->config['encryption_method']);
            $iv     = random_bytes($ivlen);
            $cipher = openssl_encrypt($xmlString, $this->config['encryption_method'], $this->config['encryption_key'], OPENSSL_RAW_DATA, $iv);
            $hmac   = hash_hmac('sha256', $cipher ?: '', $this->config['encryption_key'], true);
            $payload = base64_encode($iv . $hmac . ($cipher ?: ''));
        }

        file_put_contents($fileName, $payload);

        $index = $this->readJson($this->archiveIndexPath);
        $index[$docId] = [
            'file'      => $fileName,
            'timestamp' => $this->createTimestamp(),
            'patientId' => $patientId,
            'sha256'    => hash('sha256', $xmlString),
        ];
        file_put_contents($this->archiveIndexPath, json_encode($index, JSON_PRETTY_PRINT));

        $this->logAudit($docId, [
            'action'    => 'archive',
            'file'      => $fileName,
            'patientId' => $patientId,
            'timestamp' => $this->createTimestamp(),
        ]);
    }

    /**
     * Duplicate detection:
     * - If $fingerprintJson is provided, detect duplicates by hash of the fingerprint
     * - Otherwise, no-op (legacy behavior)
     */
    protected function checkDuplicate(?string $patientId, ?string $fingerprintJson = null): bool
    {
        if (!$patientId || !$fingerprintJson) { return false; }
        $needleHash = hash('sha256', $fingerprintJson);
        $index = $this->readJson($this->archiveIndexPath);
        foreach ($index as $doc) {
            if (($doc['patientId'] ?? null) === $patientId && ($doc['contentHash'] ?? null) === $needleHash) {
                return true;
            }
        }
        return false;
    }

    protected function logAudit(string $docId, array $metadata): void
    {
        $audit = $this->readJson($this->auditLogPath);
        $audit[$docId] = array_merge($audit[$docId] ?? [], $metadata);
        file_put_contents($this->auditLogPath, json_encode($audit, JSON_PRETTY_PRINT));
    }

    /** @return array<string,mixed> */
    protected function readJson(string $path): array
    {
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') { return []; }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    // ================================================================
    // Header & Sections
    // ================================================================

    /** Build CDA Header including required elements and templateIds */
    protected function buildHeader(
        DOMDocument $doc,
        DOMElement $root,
        string $uuid,
        string $timestamp,
        array $patientData,
        array $providerData,
        string $templateType
    ): void {
        $hdr = $this->config['header'];

        // realmCode
        $realm = $doc->createElement('realmCode');
        $realm->setAttribute('code', (string)($hdr['realmCode'] ?? 'US'));
        $root->appendChild($realm);

        // typeId
        $typeId = $doc->createElement('typeId');
        $typeId->setAttribute('root', (string)$hdr['typeId_root']);
        $typeId->setAttribute('extension', (string)$hdr['typeId_extension']);
        $root->appendChild($typeId);

        // templateId(s) per document type
        $tplOids = $hdr['templateIds'][$templateType] ?? [];
        foreach ($tplOids as $oid) {
            $tid = $doc->createElement('templateId');
            $tid->setAttribute('root', (string)$oid);
            $root->appendChild($tid);
        }

        // Document id
        $id = $doc->createElement('id');
        $id->setAttribute('root', '2.16.840.1.113883.19.5.99999.1'); // example OID
        $id->setAttribute('extension', $uuid);
        $root->appendChild($id);

        // REQUIRED <code>
        $code = $doc->createElement('code');
        $code->setAttribute('code', '34133-9'); // "Summarization of episode note"
        $code->setAttribute('codeSystem', '2.16.840.1.113883.6.1'); // LOINC
        $code->setAttribute('displayName', 'Summarization of episode note');
        $root->appendChild($code);

        // title
        $title = $doc->createElement('title', $templateType . ' Document');
        $root->appendChild($title);

        // effectiveTime
        $effectiveTime = $doc->createElement('effectiveTime');
        $effectiveTime->setAttribute('value', $timestamp);
        $root->appendChild($effectiveTime);

        // confidentialityCode
        $conf = $doc->createElement('confidentialityCode');
        $conf->setAttribute('code', (string)$hdr['confidentialityCode']);
        $conf->setAttribute('codeSystem', (string)$hdr['confidentialityCodeSystem']);
        $root->appendChild($conf);

        // languageCode
        $lang = $doc->createElement('languageCode');
        $lang->setAttribute('code', (string)$hdr['languageCode']);
        $root->appendChild($lang);

        // recordTarget → patientRole → patient
        $this->addRecordTarget($doc, $root, $patientData);

        // author / custodian / legalAuthenticator
        $this->addProviderInfo($doc, $root, $providerData);

        // documentationOf/serviceEvent (optional but common)
        $this->addServiceEvent($doc, $root, $patientData, $providerData);
    }

    protected function addRecordTarget(DOMDocument $doc, DOMElement $root, array $patientData): void
    {
        $recordTarget = $doc->createElement('recordTarget');
        $patientRole  = $doc->createElement('patientRole');

        // patient identifiers
        $id = $doc->createElement('id');
        $id->setAttribute('root', '2.16.840.1.113883.19.5.99999.2'); // assigning authority OID
        $id->setAttribute('extension', (string)($patientData['id'] ?? 'UNKNOWN'));
        $patientRole->appendChild($id);

        // address
        if (!empty($patientData['address'])) {
            $addr = $doc->createElement('addr');
            $street = $doc->createElement('streetAddressLine', (string)$patientData['address']);
            $addr->appendChild($street);
            $patientRole->appendChild($addr);
        }

        // telecom 
        if (!empty($patientData['telecom'])) {
            $tel = $doc->createElement('telecom');
            $tel->setAttribute('value', (string)$patientData['telecom']);
            $patientRole->appendChild($tel);
        }

        // patient element
        $patient = $doc->createElement('patient');

        // proper CDA-compliant <name>
        $nameEl = $doc->createElement('name');
        $fullName = trim((string)($patientData['name'] ?? 'UNKNOWN'));
        $parts = explode(' ', $fullName, 2);

        $given = $doc->createElement('given', $parts[0] ?? 'UNKNOWN');
        $nameEl->appendChild($given);

        if (isset($parts[1])) {
            $family = $doc->createElement('family', $parts[1]);
            $nameEl->appendChild($family);
        }

        $patient->appendChild($nameEl);

        // gender
        if (!empty($patientData['gender'])) {
            $adminSex = $doc->createElement('administrativeGenderCode');
            $adminSex->setAttribute('code', (string)$patientData['gender']); // M|F|U
            $adminSex->setAttribute('codeSystem', '2.16.840.1.113883.5.1');
            $patient->appendChild($adminSex);
        }

        // birth time
        if (!empty($patientData['birthTime'])) {
            $birth = $doc->createElement('birthTime');
            $birth->setAttribute('value', (string)$patientData['birthTime']); // YYYYMMDD
            $patient->appendChild($birth);
        }

        $patientRole->appendChild($patient);
        $recordTarget->appendChild($patientRole);
        $root->appendChild($recordTarget);
    }

    protected function addProviderInfo(DOMDocument $doc, DOMElement $root, array $providerData): void
    {
        // ===== AUTHOR =====
        $author = $doc->createElement('author');

        $time = $doc->createElement('time');
        $time->setAttribute('value', $this->createTimestamp());
        $author->appendChild($time);

        $assignedAuthor = $doc->createElement('assignedAuthor');

        // id for author
        $aid = $doc->createElement('id');
        $aid->setAttribute('extension', (string)($providerData['authorId'] ?? 'UNKNOWN'));
        $assignedAuthor->appendChild($aid);

        // assignedPerson → name → given
        $assignedPerson = $doc->createElement('assignedPerson');
        $nameEl = $doc->createElement('name');
        $given = $doc->createElement('given', (string)($providerData['authorName'] ?? 'UNKNOWN'));
        $nameEl->appendChild($given);
        $assignedPerson->appendChild($nameEl);
        $assignedAuthor->appendChild($assignedPerson);

        $author->appendChild($assignedAuthor);
        $root->appendChild($author);

        // ===== CUSTODIAN =====
        $custodian = $doc->createElement('custodian');
        $assignedCustodian = $doc->createElement('assignedCustodian');
        $cOrg = $doc->createElement('representedCustodianOrganization');
        $cOrg->appendChild($doc->createElement('id'));
        $cOrg->appendChild($doc->createElement('name', (string)($providerData['custodianName'] ?? 'UNKNOWN')));
        $assignedCustodian->appendChild($cOrg);
        $custodian->appendChild($assignedCustodian);
        $root->appendChild($custodian);

        // ===== LEGAL AUTHENTICATOR =====
        $legal = $doc->createElement('legalAuthenticator');

        $legalTime = $doc->createElement('time');
        $legalTime->setAttribute('value', $this->createTimestamp());
        $legal->appendChild($legalTime);

        $sigCode = $doc->createElement('signatureCode');
        $sigCode->setAttribute('code', 'S');
        $legal->appendChild($sigCode);

        $assignedEntity = $doc->createElement('assignedEntity');
        $assignedEntity->appendChild($doc->createElement('id')); // placeholder id

        $assignedPerson = $doc->createElement('assignedPerson');
        $lname = $doc->createElement('name');
        $givenL = $doc->createElement('given', (string)($providerData['legalAuthenticatorName'] ?? 'UNKNOWN'));
        $lname->appendChild($givenL);
        $assignedPerson->appendChild($lname);
        $assignedEntity->appendChild($assignedPerson);

        $legal->appendChild($assignedEntity);
        $root->appendChild($legal);
    }

    protected function addServiceEvent(DOMDocument $doc, DOMElement $root, array $patientData, array $providerData): void
    {
        $documentationOf = $doc->createElement('documentationOf');
        $serviceEvent    = $doc->createElement('serviceEvent');
        $serviceEvent->setAttribute('classCode', 'PCPR');

        // effectiveTime with low/high
        $effectiveTime = $doc->createElement('effectiveTime');
        $low  = $doc->createElement('low');
        $low->setAttribute('value', $this->createTimestamp());
        $high = $doc->createElement('high');
        $high->setAttribute('value', $this->createTimestamp());
        $effectiveTime->appendChild($low);
        $effectiveTime->appendChild($high);
        $serviceEvent->appendChild($effectiveTime);

        // performer → assignedEntity → assignedPerson
        $performer = $doc->createElement('performer');
        $performer->setAttribute('typeCode', 'PRF');

        $assignedEntity = $doc->createElement('assignedEntity');
        $assignedEntity->appendChild($doc->createElement('id')); // placeholder id

        $assignedPerson = $doc->createElement('assignedPerson');
        $pname = $doc->createElement('name');
        $pgiven = $doc->createElement('given', (string)($providerData['authorName'] ?? 'UNKNOWN'));
        $pname->appendChild($pgiven);
        $assignedPerson->appendChild($pname);

        $assignedEntity->appendChild($assignedPerson);
        $performer->appendChild($assignedEntity);
        $serviceEvent->appendChild($performer);

        $documentationOf->appendChild($serviceEvent);
        $root->appendChild($documentationOf);
    }

    /**
     * Map MedSov internal data to CDA sections. Ensures narrative <text> exists and is
     * linked to coded entries using <content ID="..."> + <reference value="#..."> pattern.
     */
    protected function mapMedsovDataToSections(array $medsovData, string $templateType = 'CCD'): array
    {
        $sectionKeys = [
            'Problems','Allergies','Medications','Procedures','Results','Encounters','Vital Signs','Plan of Care'
        ];

        $sections = [];
        foreach ($sectionKeys as $key) {
            $items = $medsovData[$key] ?? [];
            $sections[] = [
                'title'   => $key,
                'text'    => $this->buildDefaultNarrative($key, $items),
                'entries' => array_map(function ($item) {
                    return [
                        'code'           => $item['code']           ?? null,
                        'codeSystem'     => $item['codeSystem']     ?? null,
                        'codeSystemName' => $item['codeSystemName'] ?? null,
                        'displayName'    => $item['displayName']    ?? null,
                        'value'          => $item['value']          ?? null,
                        'unit'           => $item['unit']           ?? null,
                    ];
                }, $items),
            ];
        }
        return $sections;
    }

    protected function buildDefaultNarrative(string $title, array $items): string
    {
        if (empty($items)) { return "No known $title."; }
        // Plain narrative; linkage IDs will be created in addSection()
        $lines = array_map(static function ($i) {
            $label = $i['displayName'] ?? ($i['value'] ?? ($i['code'] ?? 'item'));
            return (string)$label;
        }, $items);
        return implode("; ", $lines);
    }

    /**
     * Add a CDA Section with entries
     */
    protected function addSection(DOMDocument $doc, DOMElement $root, array $sectionData): void
    {
        // Ensure a single top-level <component><structuredBody> exists
        $structuredBody = null;
        foreach ($root->getElementsByTagName('structuredBody') as $sb) {
            $structuredBody = $sb;
            break;
        }
        if (!$structuredBody) {
            $topComponent = $doc->createElement('component');
            $structuredBody = $doc->createElement('structuredBody');
            $topComponent->appendChild($structuredBody);
            $root->appendChild($topComponent);
        }

        // For each section: add as <component><section> inside structuredBody
        $component = $doc->createElement('component');
        $section   = $doc->createElement('section');

        // ===== REQUIRED <code> first so we use LOINC codes when available =====
        $secCode = $doc->createElement('code');

        $meta = $this->sectionCodeMap[$sectionData['title'] ?? ''] ?? null;
        if ($meta) {
            $secCode->setAttribute('code', $meta['code']);
            $secCode->setAttribute('codeSystem', $meta['cs']);
            $secCode->setAttribute('displayName', $meta['display']);
        } else {
            // Fallback generic document section
            $secCode->setAttribute('code', '61149-1');
            $secCode->setAttribute('codeSystem', '2.16.840.1.113883.6.1');
            $secCode->setAttribute('displayName', $sectionData['title'] ?? 'Section');
        }
        $section->appendChild($secCode);

        // ===== <title> second =====
        $title = $doc->createElement('title', (string)($sectionData['title'] ?? ''));
        $section->appendChild($title);

        // ===== <text> third =====
        $text = $doc->createElement('text');
        $list = $doc->createElement('list');
        $i = 1;
        foreach (($sectionData['entries'] ?? []) as $entry) {
            $contentId = strtolower(preg_replace('/[^a-z0-9]+/i', '-', (string)($entry['displayName'] ?? $entry['value'] ?? 'item'))) . '-' . $i;
            $item = $doc->createElement('item');
            $content = $doc->createElement('content', (string)($entry['displayName'] ?? $entry['value'] ?? ''));
            $content->setAttribute('ID', $contentId);
            $item->appendChild($content);
            $list->appendChild($item);
            $i++;
        }
        if ($i === 1) {
            // No entries → simple paragraph
            $text->appendChild($doc->createElement('paragraph', (string)($sectionData['text'] ?? '')));
        } else {
            $text->appendChild($list);
        }
        $section->appendChild($text);

        // ===== <entry> elements last =====
        $j = 1;
        foreach (($sectionData['entries'] ?? []) as $entryData) {
            $entry = $doc->createElement('entry');
            $observation = $doc->createElement('observation');
            $observation->setAttribute('classCode', 'OBS');
            $observation->setAttribute('moodCode', 'EVN');

            // REQUIRED: <code> first inside <observation>
            if (!empty($entryData['code'])) {
                $code = $doc->createElement('code');
                $code->setAttribute('code', (string)$entryData['code']);
                if (!empty($entryData['codeSystem']))     { $code->setAttribute('codeSystem', (string)$entryData['codeSystem']); }
                if (!empty($entryData['codeSystemName'])) { $code->setAttribute('codeSystemName', (string)$entryData['codeSystemName']); }
                if (!empty($entryData['displayName']))    { $code->setAttribute('displayName', (string)$entryData['displayName']); }
                $observation->appendChild($code);
            }

            // THEN <text> linking to narrative
            $obsText = $doc->createElement('text');
            $refId = strtolower(preg_replace('/[^a-z0-9]+/i', '-', (string)($entryData['displayName'] ?? $entryData['value'] ?? 'item'))) . '-' . $j;
            $ref = $doc->createElement('reference');
            $ref->setAttribute('value', '#' . $refId);
            $obsText->appendChild($ref);
            $observation->appendChild($obsText);

            // THEN <value>
            if (array_key_exists('value', $entryData) && $entryData['value'] !== null && $entryData['value'] !== '') {
                if (!empty($entryData['unit'])) {
                    // Physical Quantity (PQ)
                    $val = $doc->createElement('value');
                    $val->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:type', 'PQ');
                    $val->setAttribute('value', (string)$entryData['value']);
                    $val->setAttribute('unit', (string)$entryData['unit']);
                    $observation->appendChild($val);
                } else {
                    // String/Text (ST)
                    $val = $doc->createElement('value');
                    $val->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:type', 'ST');
                    $val->textContent = (string)$entryData['value'];
                    $observation->appendChild($val);
                }
            }

            $entry->appendChild($observation);
            $section->appendChild($entry);
            $j++;
        }

        $component->appendChild($section);
        $structuredBody->appendChild($component);
    }

    // ================================================================
    // Vendor Template / Extension Handling
    // ================================================================

    /**
     * Safely apply vendor narrative fields. To avoid schema breakage, we only inject
     * simple narrative text under a dedicated section "Vendor Extensions", and place it
     * inside the structuredBody (not directly under ClinicalDocument).
     */
    protected function applyVendorTemplate(string $xmlString, array $vendorProfile): string
    {
        $this->checkACL('applyVendorTemplate');

        $doc = new DOMDocument();
        $doc->loadXML($xmlString);

        // find structuredBody 
        $structuredBody = $doc->getElementsByTagName('structuredBody')->item(0);
        if (!$structuredBody) {
            $topComponent = $doc->createElement('component');
            $structuredBody = $doc->createElement('structuredBody');
            $topComponent->appendChild($structuredBody);
            $doc->documentElement?->appendChild($topComponent);
        }

        // Build a Vendor Extensions section
        $component = $doc->createElement('component');
        $section   = $doc->createElement('section');

        // required <code> before title/text (use a generic code for extensions)
        $secCode = $doc->createElement('code');

        // Allow vendor to supply a custom section code (optional)
        $customCode = $vendorProfile['_sectionCode'] ?? null;
        if (is_array($customCode) && isset($customCode['code'], $customCode['cs'], $customCode['display'])) {
            $secCode->setAttribute('code', (string)$customCode['code']);
            $secCode->setAttribute('codeSystem', (string)$customCode['cs']);
            $secCode->setAttribute('displayName', (string)$customCode['display']);
        } else {
            $secCode->setAttribute('code', 'VENDOR_EXT');
            $secCode->setAttribute('codeSystem', '2.16.840.1.113883.5.4');
            $secCode->setAttribute('displayName', 'Vendor Extensions');
        }
        $section->appendChild($secCode);

        $title = $doc->createElement('title', 'Vendor Extensions');
        $section->appendChild($title);

        $text  = $doc->createElement('text');
        $list  = $doc->createElement('list');

        foreach ($vendorProfile as $key => $val) {
            if ($key === '_sectionCode') { continue; }
            if (!in_array($key, $this->vendorWhitelist, true)) { continue; }
            $item = $doc->createElement('item', $key . ': ' . (string)$val);
            $list->appendChild($item);
        }

        if ($list->hasChildNodes()) {
            $text->appendChild($list);
            $section->appendChild($text);
            $component->appendChild($section);

            // append inside structuredBody
            $structuredBody->appendChild($component);
        }

        return (string)$doc->saveXML();
    }

    // ================================================================
    // Utilities
    // ================================================================

    protected function generateUUID(): string
    {
        // RFC 4122 v4
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }


    protected function createTimestamp(string $tz = 'utc'): string
{
    // If caller provided a custom function
    if (is_callable($this->config['datetime_fn'])) {
        return (string)($this->config['datetime_fn'])('YmdHis');
    }

    // Prefer MedSovDateTime instance if available
    if (class_exists('\MedSovCommon\MedSovDateTime')) {
        try {
            $dt = new \MedSovCommon\MedSovDateTime(system_timezone: 'UTC');
            return $dt->now($tz)->format('YmdHis'); // instance call
        } catch (\Throwable $e) {
            // fall through
        }
    }

    // Fallback
    return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('YmdHis');
}

    // ================================================================
    // Hooks & API Aliases
    // ================================================================

    public function setOnImportCallback(callable $cb): void { $this->onImportCallback = $cb; }
    public function setOnGenerateCallback(callable $cb): void { $this->onGenerateCallback = $cb; }

    // Backward-compatible aliases
    public function generateCDA(...$args) { return $this->generateDocument(...$args); }
    public function parseCDA(string $xml): array { return $this->parseDocument($xml); }
    public function validateCDA(string $xml, string $schemaKey = 'cda_r2_master'): bool { return $this->validateDocument($xml, $schemaKey); }

        // ================================================================
    // Cross-standard Conversion — CDA → FHIR (minimal starter)
    // ================================================================
    /**
     * Convert a CDA XML document into a minimal FHIR Bundle.
     * Uses parseDocument() for header/patient extraction.
     */
    public function toFHIRBundle(string $xmlString): array
    {
        $parsed = $this->parseDocument($xmlString);

        // Build Composition from CDA header
        $composition = [
            'resourceType' => 'Composition',
            'id'           => $parsed['id']['extension'] ?? $this->generateUUID(),
            'status'       => 'final',
            'type'         => [
                'coding' => [[
                    'system'  => 'http://loinc.org',
                    'code'    => '34133-9',
                    'display' => 'Summarization of episode note',
                ]],
            ],
            'date'         => $this->iso8601FromYmdHis($parsed['effectiveTime'] ?? null),
            'title'        => 'CDA Converted Document',
            'confidentiality' => $parsed['confidentiality']['code'] ?? 'N',
            'language'     => $parsed['languageCode'] ?? 'en',
        ];

        // Build Patient (minimal)
        $patientEntry = null;
        if (!empty($parsed['patient'])) {
            $pid   = $parsed['patient']['id']   ?? $this->generateUUID();
            $pname = $parsed['patient']['name'] ?? null;
            $patient = [
                'resourceType' => 'Patient',
                'id'           => $pid,
            ];
            if ($pname) {
                $patient['name'] = [['text' => $pname]];
            }
            $patientEntry = ['resource' => $patient];

            // Link Composition.subject to Patient
            $composition['subject'] = ['reference' => 'Patient/'.$pid];
        }

        // Build Bundle (document)
        $bundle = [
            'resourceType' => 'Bundle',
            'type'         => 'document',
            'timestamp'    => $this->iso8601FromYmdHis($parsed['effectiveTime'] ?? null) ?? date('c'),
            'entry'        => [
                ['resource' => $composition],
            ],
        ];
        if ($patientEntry) {
            $bundle['entry'][] = $patientEntry;
        }

        return $bundle;
    }

    /**
     * Helper: convert CDA style YYYYMMDD[HHMMSS] to ISO8601 (UTC) if possible.
     */
    private function iso8601FromYmdHis(?string $yyyymmddHis): ?string
    {
        if (!$yyyymmddHis) return null;
        // allow YYYYMMDD or YYYYMMDDHHMMSS
        $len = strlen($yyyymmddHis);
        if ($len < 8) return null;
        $y = substr($yyyymmddHis, 0, 4);
        $m = substr($yyyymmddHis, 4, 2);
        $d = substr($yyyymmddHis, 6, 2);
        $H = $len >= 10 ? substr($yyyymmddHis, 8, 2) : '00';
        $i = $len >= 12 ? substr($yyyymmddHis,10, 2) : '00';
        $s = $len >= 14 ? substr($yyyymmddHis,12, 2) : '00';
        $iso = sprintf('%s-%s-%sT%s:%s:%sZ', $y, $m, $d, $H, $i, $s);
        return $iso;
    }

}

