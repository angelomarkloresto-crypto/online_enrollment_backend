<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/staff_auth.php";
staff_start_session();

require_active_staff($conn);

if (!class_exists("ZipArchive")) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "DOCX export requires the PHP ZIP extension."]);
    exit;
}

$sectionId = filter_var($_GET["section_id"] ?? null, FILTER_VALIDATE_INT);
if (!$sectionId || $sectionId < 1) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid section_id is required."]);
    exit;
}

$search = trim((string)($_GET["search"] ?? ""));
$fromDate = trim((string)($_GET["from_date"] ?? ""));
$toDate = trim((string)($_GET["to_date"] ?? ""));
$datePattern = '/^\d{4}-\d{2}-\d{2}$/';
$isValidDate = static function ($date) use ($datePattern) {
    if ($date === "") {
        return true;
    }
    if (!preg_match($datePattern, $date)) {
        return false;
    }
    $parts = explode("-", $date);
    return checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0]);
};
if (strlen($search) > 100
    || !$isValidDate($fromDate)
    || !$isValidDate($toDate)
    || ($fromDate !== "" && $toDate !== "" && $fromDate > $toDate)) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Search or date filters are invalid."]);
    exit;
}

$sectionStmt = $conn->prepare("SELECT grade_level, section_name FROM sections WHERE section_id = ? LIMIT 1");
if (!$sectionStmt) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load section details."]);
    $conn->close();
    exit;
}
$sectionStmt->bind_param("i", $sectionId);
if (!$sectionStmt->execute()) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load section details."]);
    $sectionStmt->close();
    $conn->close();
    exit;
}
$sectionResult = $sectionStmt->get_result();
if ($sectionResult->num_rows === 0) {
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "Section not found."]);
    $sectionStmt->close();
    $conn->close();
    exit;
}
$section = $sectionResult->fetch_assoc();
$sectionStmt->close();

$sql = "
    SELECT
        CONCAT_WS(' ', s.first_name, NULLIF(s.middle_name, ''), s.last_name, NULLIF(s.extension_name, '')) AS student_name,
        d.amount,
        d.reference_number,
        d.purpose,
        d.submitted_at
    FROM donation_records d
    INNER JOIN students s ON s.student_id = d.student_id
    WHERE d.section_id = ?
";
$types = "i";
$params = [$sectionId];
if ($search !== "") {
    $sql .= " AND (CONCAT_WS(' ', s.first_name, s.middle_name, s.last_name) LIKE ? OR d.reference_number LIKE ? OR d.purpose LIKE ? OR d.sender_name LIKE ?)";
    $like = "%" . $search . "%";
    $types .= "ssss";
    array_push($params, $like, $like, $like, $like);
}
if ($fromDate !== "") {
    $sql .= " AND d.submitted_at >= ?";
    $types .= "s";
    $params[] = $fromDate . " 00:00:00";
}
if ($toDate !== "") {
    $sql .= " AND d.submitted_at < (?::date + INTERVAL '1 day')";
    $types .= "s";
    $params[] = $toDate . " 00:00:00";
}
$sql .= " ORDER BY d.submitted_at DESC, d.donation_id DESC";

$stmt = $conn->prepare($sql);
if (!$stmt) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not prepare the donation export."]);
    exit;
}
$stmt->bind_param($types, ...$params);
if (!$stmt->execute()) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load donation records for export."]);
    $stmt->close();
    exit;
}
$result = $stmt->get_result();
$rows = [];
$totalAmount = 0.0;
while ($row = $result->fetch_assoc()) {
    $rows[] = $row;
    $totalAmount += (float)$row["amount"];
}
$stmt->close();
$conn->close();

$xmlText = static function ($value) {
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$value);
    return htmlspecialchars($text, ENT_XML1 | ENT_COMPAT, "UTF-8");
};
$makeCell = static function ($value) use ($xmlText) {
    return '<w:tc><w:tcPr><w:tcW w:w="2000" w:type="dxa"/></w:tcPr><w:p><w:r><w:t xml:space="preserve">'
        . $xmlText($value)
        . '</w:t></w:r></w:p></w:tc>';
};
$tableRows = "";
$tableRows .= "<w:tr>" . $makeCell("Student") . $makeCell("Amount") . $makeCell("Reference No.") . $makeCell("Purpose") . $makeCell("Submission Date") . "</w:tr>";
foreach ($rows as $row) {
    $tableRows .= "<w:tr>"
        . $makeCell($row["student_name"])
        . $makeCell("PHP " . number_format((float)$row["amount"], 2))
        . $makeCell($row["reference_number"])
        . $makeCell($row["purpose"])
        . $makeCell(date("Y-m-d H:i", strtotime($row["submitted_at"])))
        . "</w:tr>";
}

$documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
    . '<w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Donation Records - Grade ' . $xmlText($section["grade_level"]) . ' '
    . $xmlText($section["section_name"]) . '</w:t></w:r></w:p>'
    . '<w:p><w:r><w:t>Total records: ' . count($rows) . ' | Total amount: PHP ' . number_format($totalAmount, 2) . '</w:t></w:r></w:p>'
    . '<w:tbl><w:tblPr><w:tblBorders>'
    . '<w:top w:val="single" w:sz="4" w:space="0" w:color="808080"/>'
    . '<w:left w:val="single" w:sz="4" w:space="0" w:color="808080"/>'
    . '<w:bottom w:val="single" w:sz="4" w:space="0" w:color="808080"/>'
    . '<w:right w:val="single" w:sz="4" w:space="0" w:color="808080"/>'
    . '<w:insideH w:val="single" w:sz="4" w:space="0" w:color="D0D0D0"/>'
    . '<w:insideV w:val="single" w:sz="4" w:space="0" w:color="D0D0D0"/>'
    . '</w:tblBorders></w:tblPr>' . $tableRows . '</w:tbl>'
    . '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="720" w:right="720" w:bottom="720" w:left="720" w:header="360" w:footer="360" w:gutter="0"/></w:sectPr>'
    . '</w:body></w:document>';

$tempFile = tempnam(sys_get_temp_dir(), "donations_docx_");
if ($tempFile === false) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not create the DOCX export."]);
    exit;
}

$zip = new ZipArchive();
$opened = $zip->open($tempFile, ZipArchive::OVERWRITE);
if ($opened !== true) {
    @unlink($tempFile);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not create the DOCX package."]);
    exit;
}

$entriesAdded = $zip->addFromString("[Content_Types].xml", '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
    . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
    . '<Default Extension="xml" ContentType="application/xml"/>'
    . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
    . '</Types>');
$entriesAdded = $zip->addFromString("_rels/.rels", '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
    . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
    . '</Relationships>') && $entriesAdded;
$entriesAdded = $zip->addFromString("word/document.xml", $documentXml) && $entriesAdded;
$closed = $zip->close();

if (!$entriesAdded || !$closed) {
    @unlink($tempFile);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not finalize the DOCX export."]);
    exit;
}

$downloadName = "donations_grade_" . (int)$section["grade_level"] . "_" . preg_replace('/[^A-Za-z0-9_-]+/', '_', $section["section_name"]) . ".docx";
header("Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document");
header('Content-Disposition: attachment; filename="' . $downloadName . '"');
header("Content-Length: " . filesize($tempFile));
readfile($tempFile);
@unlink($tempFile);
?>
