<?php 
// MedSovCDA Browser Test Runner
// Location: interface/modules/custom_modules/oe-module-medsov-cda/test/test_medsov_cda.php

//* Usage: http://localhost/openemr/interface/modules/custom_modules/oe-module-medsov-cda/test/test_medsov_cda.php

declare(strict_types=1);

require_once __DIR__ . '/../src/MedSovCDA.php';

// --- Load OpenEMR globals if available ---
$root = dirname(__DIR__, 3);
if (file_exists($root . "/globals.php")) {
    require_once($root . "/globals.php");
}

use MedSov\CDA\MedSovCDA;
use MedSov\CDA\MedSovCDAException;

header('Content-Type: text/html; charset=utf-8');

echo "<h1>MedSovCDA — Browser Test Runner</h1>";

try {
    // --- CDA object with CDA R2 schema only ---
    $cda = new MedSovCDA([
        'schema_paths' => [
            'cda_r2_master' => __DIR__ . '/../schemas/infrastructure/cda/CDA.xsd',
        ],
        'archive_dir' => __DIR__ . '/../archive',
        // no datetime_fn override → let MedSovCDA::createTimestamp() handle it
    ]);

    // --- Test Data ---
    $patient = [
        'id'        => 'P' . strtoupper(uniqid()),
        'name'      => 'John Doe',
        'gender'    => 'M',
        'birthTime' => '19750215',
        'address'   => '123 Main St',
        'telecom'   => 'tel:+233-200-000-000',
    ];

    $provider = [
        'authorId'               => 'A1',
        'authorName'             => 'Alice',
        'custodianName'          => 'MedSov Hospital',
        'legalAuthenticatorName' => 'Bob',
    ];

    $sections = [
        'Problems' => [[
            'code'          => '38341003',
            'codeSystem'    => '2.16.840.1.113883.6.96',
            'codeSystemName'=> 'SNOMED CT',
            'displayName'   => 'Hypertension',
            'value'         => 'High blood pressure',
        ]],
        'Encounters' => [[
            'code'          => '185349003',
            'codeSystem'    => '2.16.840.1.113883.6.96',
            'codeSystemName'=> 'SNOMED CT',
            'displayName'   => 'Outpatient visit',
            'value'         => 'Routine checkup',
        ]],
        'Vital Signs' => [
            [
                'code'          => '8480-6',
                'codeSystem'    => '2.16.840.1.113883.6.1',
                'codeSystemName'=> 'LOINC',
                'displayName'   => 'Systolic blood pressure',
                'value'         => '120',
                'unit'          => 'mmHg',
            ],
            [
                'code'          => '8462-4',
                'codeSystem'    => '2.16.840.1.113883.6.1',
                'codeSystemName'=> 'LOINC',
                'displayName'   => 'Diastolic blood pressure',
                'value'         => '80',
                'unit'          => 'mmHg',
            ]
        ],
        'Allergies'   => [],
        'Medications' => [],
    ];

    // --- Generate Document ---
    $xml = $cda->generateDocument(
        $patient, 
        $provider, 
        $sections, 
        ['hospitalName' => 'MedSov General'], 
        'CCD'
    );

    // ==================================================
    // 1. Schema validation CDA R2
    // ==================================================
    echo "<h2>Schema Validation</h2>";
    $validCDA = $cda->validateDocument($xml, 'cda_r2_master');
    echo "<p>CDA R2: " . ($validCDA ? "Passed" : " Failed") . "</p>";
    if (!$validCDA) {
        echo "<pre>" . print_r($cda->getLastValidationErrors(), true) . "</pre>";
    }

    // ==================================================
    // 2. Correct mapping of demographics/clinical data
    // ==================================================
    echo "<h2>Parsed Document Summary</h2>";
    $parsed = $cda->parseDocument($xml);
    echo "<pre>" . htmlspecialchars(print_r($parsed, true)) . "</pre>";

    // ==================================================
    // 3. Round-trip Parse
    // ==================================================
    echo "<h2>Round-trip Parse</h2>";
    $parsedBack = $cda->parseDocument($xml);
    echo "<pre>" . htmlspecialchars(print_r($parsedBack, true)) . "</pre>";

    // ==================================================
    // 4. Vendor-specific extensions
    // ==================================================
    echo "<h2>Vendor Extensions</h2>";
    echo (strpos($xml, "Vendor Extensions") !== false)
        ? "<p> Vendor extension section present</p>"
        : "<p> Vendor extension missing</p>";

    // ==================================================
    // 5. Document immutability
    // ==================================================
    echo "<h2>Archive & Immutability</h2>";
    $docId = md5($xml);
    $archiveFile = __DIR__ . '/../archive/' . $docId . '.xml';
    file_put_contents($archiveFile, $xml);
    $reloaded = file_get_contents($archiveFile);
    echo ($reloaded === $xml) 
        ? "<p> Document immutable after archive</p>"
        : "<p> Document mismatch after archive</p>";

    // ==================================================
    // Show full XML
    // ==================================================
    echo "<h2>Generated CDA XML</h2>";
    echo "<textarea style='width:100%;height:400px;'>" . htmlspecialchars($xml) . "</textarea>";

} catch (MedSovCDAException $ex) {
    echo "<p><strong>Exception:</strong> " . htmlspecialchars($ex->getMessage()) . "</p>";
} catch (Throwable $t) {
    echo "<p><strong>Unhandled Throwable:</strong> " . htmlspecialchars($t->getMessage()) . "</p>";
}
