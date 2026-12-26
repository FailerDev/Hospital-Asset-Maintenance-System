<?php
/**
 * src/modules/documents/templates.php
 *
 * จัดการแม่แบบเอกสาร (doc_templates/doc_template_fields) — F01, เฟส 5 ส่วนที่ 1
 *
 * ไม่มีขั้นตอนอนุมัติ (single permission document.template.manage ครอบทุก action) —
 * updateTemplateBody() bump version ทุกครั้งที่แก้เนื้อหา (ตามที่ตกลงในสเปก หัวข้อ 6) เอกสารที่
 * พิมพ์ไปแล้วก่อนหน้าไม่กระทบเพราะเก็บเป็น snapshot แยกไว้ใน generated_document_bodies (แผน F02)
 */

/**
 * ทำความสะอาด HTML ของแม่แบบเอกสารด้วย allowlist (ป้องกัน Stored XSS)
 *
 * คงแท็กโครงสร้างเอกสาร/ตาราง/สไตล์การพิมพ์ที่ปลอดภัย และคง placeholder {{...}}/{{#...}}
 * ไว้ครบถ้วน (ไม่ผ่าน DOMDocument ซึ่งจะ foster-parent ข้อความ {{#items}} หลุดออกนอก <table>)
 * ขณะที่ตัด <script>, <iframe>, <object>, <embed>, <svg>, <style>, attribute on*, URL
 * แบบ javascript:/vbscript:/data: และ CSS expression()/url() ออกทั้งหมด
 */
function sanitizeTemplateHtml(string $html): string
{
    if ($html === '') {
        return '';
    }

    // ลบ null bytes
    $clean = str_replace("\0", '', $html);

    // 1. ตัดบล็อกแท็กอันตรายพร้อมเนื้อหาภายใน (วนซ้ำกันการซ้อนแท็กเช่น <scr<script>ipt>)
    $dangerousBlocks = 'script|style|iframe|object|embed|applet|svg|math|noscript|template|form|textarea|title|frameset|frame';
    do {
        $prev = $clean;
        $clean = preg_replace('/<\s*(' . $dangerousBlocks . ')\b[^>]*>.*?<\s*\/\s*\1\s*>/is', '', $clean);
        $clean = preg_replace('/<\s*\/?\s*(?:' . $dangerousBlocks . '|base|meta|link|input|button|select|option)\b[^>]*>/is', '', $clean);
    } while ($clean !== $prev);

    // 2. ตัด HTML comments / processing instructions / declarations
    $clean = preg_replace('/<!--.*?-->/s', '', $clean);
    $clean = preg_replace('/<\?.*?\?>/s', '', $clean);
    $clean = preg_replace('/<![^>]*>/s', '', $clean);

    // 3. กรองทุกแท็กด้วย allowlist แท็ก + allowlist attribute + allowlist CSS property
    static $allowedTags = [
        'div' => true, 'p' => true, 'span' => true, 'br' => true, 'hr' => true,
        'strong' => true, 'b' => true, 'em' => true, 'i' => true, 'u' => true,
        's' => true, 'del' => true, 'ins' => true, 'sub' => true, 'sup' => true,
        'small' => true, 'mark' => true, 'center' => true, 'blockquote' => true,
        'pre' => true, 'code' => true, 'a' => true,
        'h1' => true, 'h2' => true, 'h3' => true, 'h4' => true, 'h5' => true, 'h6' => true,
        'ul' => true, 'ol' => true, 'li' => true, 'dl' => true, 'dt' => true, 'dd' => true,
        'table' => true, 'thead' => true, 'tbody' => true, 'tfoot' => true,
        'tr' => true, 'th' => true, 'td' => true, 'caption' => true, 'colgroup' => true, 'col' => true,
    ];
    static $voidTags = ['br' => true, 'hr' => true, 'col' => true];
    static $globalAttrs = [
        'class' => true, 'style' => true, 'align' => true, 'valign' => true,
        'dir' => true, 'title' => true, 'width' => true, 'height' => true,
    ];
    static $tableAttrs = [
        'border' => true, 'cellpadding' => true, 'cellspacing' => true,
        'colspan' => true, 'rowspan' => true, 'scope' => true,
    ];
    static $tableTagNames = [
        'table' => true, 'thead' => true, 'tbody' => true, 'tfoot' => true,
        'tr' => true, 'th' => true, 'td' => true, 'colgroup' => true, 'col' => true,
    ];

    $clean = preg_replace_callback(
        '/<(\/?)\s*([a-zA-Z][a-zA-Z0-9:-]*)((?:\s+[^<>]*)?)\s*(\/?)>/',
        function (array $m) use ($allowedTags, $voidTags, $globalAttrs, $tableAttrs, $tableTagNames): string {
            $isClose = ($m[1] === '/');
            $tag = strtolower($m[2]);

            if (!isset($allowedTags[$tag])) {
                return '';
            }
            if ($isClose) {
                return isset($voidTags[$tag]) ? '' : "</{$tag}>";
            }

            $attrRaw = trim($m[3]);
            $keptAttrs = [];

            if ($attrRaw !== '') {
                preg_match_all(
                    '/([a-zA-Z_:][a-zA-Z0-9_.:-]*)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/',
                    $attrRaw,
                    $attrMatches,
                    PREG_SET_ORDER
                );

                foreach ($attrMatches as $am) {
                    $attrName = strtolower($am[1]);
                    if (strncmp($attrName, 'on', 2) === 0 || $attrName === 'srcdoc' || $attrName === 'formaction') {
                        continue;
                    }

                    $attrVal = '';
                    if (isset($am[2]) && $am[2] !== '') {
                        $attrVal = $am[2];
                    } elseif (isset($am[3]) && $am[3] !== '') {
                        $attrVal = $am[3];
                    } elseif (isset($am[4]) && $am[4] !== '') {
                        $attrVal = $am[4];
                    }

                    $allowed = isset($globalAttrs[$attrName])
                        || (isset($tableTagNames[$tag]) && isset($tableAttrs[$attrName]))
                        || ($tag === 'a' && in_array($attrName, ['href', 'target', 'rel'], true));

                    if (!$allowed) {
                        continue;
                    }

                    if ($attrName === 'style') {
                        $sanStyle = _sanitizeTemplateStyle($attrVal);
                        if ($sanStyle !== '') {
                            $keptAttrs['style'] = $sanStyle;
                        }
                    } elseif ($attrName === 'href') {
                        $decoded = html_entity_decode($attrVal, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                        $decodedClean = preg_replace('/[\x00-\x20]+/', '', $decoded);
                        if (preg_match('/^(https?:\/\/|mailto:|\/(?!\/)|#)/i', $decodedClean)) {
                            $keptAttrs['href'] = $decoded;
                        }
                    } elseif ($attrName === 'target') {
                        if (in_array($attrVal, ['_blank', '_self'], true)) {
                            $keptAttrs['target'] = $attrVal;
                            if ($attrVal === '_blank') {
                                $keptAttrs['rel'] = 'noopener noreferrer';
                            }
                        }
                    } elseif ($attrName === 'rel') {
                        if (!isset($keptAttrs['rel'])) {
                            $keptAttrs['rel'] = 'noopener noreferrer';
                        }
                    } elseif ($attrName === 'class') {
                        $cls = trim(preg_replace('/[^a-zA-Z0-9_\-\s]/', '', $attrVal));
                        if ($cls !== '') {
                            $keptAttrs['class'] = $cls;
                        }
                    } else {
                        $keptAttrs[$attrName] = html_entity_decode($attrVal, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    }
                }
            }

            $attrOut = '';
            foreach ($keptAttrs as $k => $v) {
                $attrOut .= ' ' . $k . '="' . htmlspecialchars($v, ENT_QUOTES, 'UTF-8') . '"';
            }

            return "<{$tag}{$attrOut}>";
        },
        $clean
    );

    // 4. กันแท็กเปิดที่ไม่มีเครื่องหมาย > ปิดท้าย (เช่น <script...)
    $clean = preg_replace('/<\s*(?:script|iframe|object|embed|svg|math|style)\b[^>]*/is', '', $clean);

    return $clean;
}

/**
 * กรอง inline style ด้วย allowlist property สำหรับเอกสารพิมพ์
 */
function _sanitizeTemplateStyle(string $style): string
{
    static $allowedProps = [
        'font-family' => true, 'font-size' => true, 'font-weight' => true, 'font-style' => true,
        'text-align' => true, 'text-decoration' => true, 'text-indent' => true,
        'line-height' => true, 'letter-spacing' => true, 'color' => true,
        'background-color' => true, 'background' => true,
        'width' => true, 'min-width' => true, 'max-width' => true,
        'height' => true, 'min-height' => true,
        'margin' => true, 'margin-top' => true, 'margin-right' => true, 'margin-bottom' => true, 'margin-left' => true,
        'padding' => true, 'padding-top' => true, 'padding-right' => true, 'padding-bottom' => true, 'padding-left' => true,
        'border' => true, 'border-top' => true, 'border-right' => true, 'border-bottom' => true, 'border-left' => true,
        'border-collapse' => true, 'border-spacing' => true, 'border-radius' => true,
        'vertical-align' => true, 'white-space' => true, 'word-break' => true,
        'page-break-before' => true, 'page-break-after' => true, 'page-break-inside' => true,
        'break-before' => true, 'break-after' => true, 'break-inside' => true,
        'display' => true, 'list-style-type' => true,
    ];

    $decoded = html_entity_decode($style, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $parts = explode(';', $decoded);
    $safe = [];

    foreach ($parts as $decl) {
        $decl = trim($decl);
        if ($decl === '' || strpos($decl, ':') === false) {
            continue;
        }
        [$prop, $val] = explode(':', $decl, 2);
        $prop = strtolower(trim($prop));
        $val = trim($val);

        if (!isset($allowedProps[$prop]) || $val === '') {
            continue;
        }
        // ปฏิเสธ expression(), url(), javascript:, vbscript:, @import, behavior, -moz-binding, backslash escape, CSS comment
        if (preg_match('/url\s*\(|expression\s*\(|javascript:|vbscript:|@import|behavior|-moz-binding|\\\\|\/\*/i', $val)) {
            continue;
        }
        $safe[] = "{$prop}: {$val}";
    }

    return implode('; ', $safe);
}

function createTemplate(array $data, ?int $userId = null): int
{
    global $pdo;

    $code = trim((string)($data['code'] ?? ''));
    if ($code === '' || !preg_match('/^[a-z0-9_]+$/', $code)) {
        throw new InvalidArgumentException('code ต้องเป็นตัวอักษรภาษาอังกฤษพิมพ์เล็ก ตัวเลข หรือ _ เท่านั้น และห้ามว่าง');
    }

    $nameTh = trim((string)($data['name_th'] ?? ''));
    if ($nameTh === '') {
        throw new InvalidArgumentException('กรุณาระบุชื่อแม่แบบ (name_th)');
    }

    $paperSize = (string)($data['paper_size'] ?? 'A4');
    if (!in_array($paperSize, ['A4', 'A4-landscape'], true)) {
        throw new InvalidArgumentException("paper_size ไม่ถูกต้อง: \"{$paperSize}\" ต้องเป็น A4 หรือ A4-landscape");
    }

    $dupStmt = $pdo->prepare("SELECT id FROM `doc_templates` WHERE code = ?");
    $dupStmt->execute([$code]);
    if ($dupStmt->fetchColumn() !== false) {
        throw new InvalidArgumentException("รหัสแม่แบบ \"{$code}\" มีอยู่แล้ว ใช้ซ้ำไม่ได้");
    }

    $bodyHtml = sanitizeTemplateHtml((string)($data['body_html'] ?? ''));

    $ins = $pdo->prepare(
        "INSERT INTO `doc_templates` (code, name_th, body_html, paper_size, version, is_active, created_by)
         VALUES (?, ?, ?, ?, 1, 1, ?)"
    );
    $ins->execute([$code, $nameTh, $bodyHtml, $paperSize, $userId]);

    return (int)$pdo->lastInsertId();
}

function updateTemplateBody(int $id, string $bodyHtml, ?int $userId = null): void
{
    global $pdo;

    $stmt = $pdo->prepare("SELECT id FROM `doc_templates` WHERE id = ?");
    $stmt->execute([$id]);
    if ($stmt->fetchColumn() === false) {
        throw new InvalidArgumentException("ไม่พบแม่แบบรหัส {$id}");
    }

    $cleanHtml = sanitizeTemplateHtml($bodyHtml);

    $upd = $pdo->prepare("UPDATE `doc_templates` SET body_html = ?, version = version + 1 WHERE id = ?");
    $upd->execute([$cleanHtml, $id]);
}

function setTemplateActive(int $id, bool $active): void
{
    global $pdo;

    $chk = $pdo->prepare("SELECT id FROM `doc_templates` WHERE id = ?");
    $chk->execute([$id]);
    if ($chk->fetchColumn() === false) {
        throw new InvalidArgumentException("ไม่พบแม่แบบรหัส {$id}");
    }

    $upd = $pdo->prepare("UPDATE `doc_templates` SET is_active = ? WHERE id = ?");
    $upd->execute([$active ? 1 : 0, $id]);
}

function addTemplateField(int $templateId, array $field, ?int $userId = null): int
{
    global $pdo;

    $tplStmt = $pdo->prepare("SELECT id FROM `doc_templates` WHERE id = ?");
    $tplStmt->execute([$templateId]);
    if ($tplStmt->fetchColumn() === false) {
        throw new InvalidArgumentException("ไม่พบแม่แบบรหัส {$templateId}");
    }

    $fieldKey = trim((string)($field['field_key'] ?? ''));
    if ($fieldKey === '' || !preg_match('/^[a-zA-Z0-9_]+$/', $fieldKey)) {
        throw new InvalidArgumentException('field_key ต้องเป็นตัวอักษร ตัวเลข หรือ _ เท่านั้น และห้ามว่าง');
    }

    $labelTh = trim((string)($field['label_th'] ?? ''));
    if ($labelTh === '') {
        throw new InvalidArgumentException('กรุณาระบุคำอธิบาย (label_th) ของ placeholder');
    }

    $isLoop = !empty($field['is_loop']) ? 1 : 0;

    $dupStmt = $pdo->prepare("SELECT id FROM `doc_template_fields` WHERE template_id = ? AND field_key = ?");
    $dupStmt->execute([$templateId, $fieldKey]);
    if ($dupStmt->fetchColumn() !== false) {
        throw new InvalidArgumentException("placeholder \"{$fieldKey}\" มีอยู่แล้วในแม่แบบนี้ ใช้ซ้ำไม่ได้");
    }

    $sortStmt = $pdo->prepare("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM `doc_template_fields` WHERE template_id = ?");
    $sortStmt->execute([$templateId]);
    $sortOrder = (int)$sortStmt->fetchColumn();

    $ins = $pdo->prepare(
        "INSERT INTO `doc_template_fields` (template_id, field_key, label_th, is_loop, sort_order)
         VALUES (?, ?, ?, ?, ?)"
    );
    $ins->execute([$templateId, $fieldKey, $labelTh, $isLoop, $sortOrder]);

    return (int)$pdo->lastInsertId();
}

function removeTemplateField(int $fieldId, ?int $templateId = null): void
{
    global $pdo;

    if ($templateId !== null) {
        $stmt = $pdo->prepare("DELETE FROM `doc_template_fields` WHERE id = ? AND template_id = ?");
        $stmt->execute([$fieldId, $templateId]);
    } else {
        $stmt = $pdo->prepare("DELETE FROM `doc_template_fields` WHERE id = ?");
        $stmt->execute([$fieldId]);
    }
    if ($stmt->rowCount() === 0) {
        throw new InvalidArgumentException("ไม่พบ placeholder รหัส {$fieldId}");
    }
}

function templateGet(int $id): ?array
{
    global $pdo;

    $stmt = $pdo->prepare("SELECT * FROM `doc_templates` WHERE id = ?");
    $stmt->execute([$id]);
    $template = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($template === false) {
        return null;
    }

    $fieldStmt = $pdo->prepare("SELECT * FROM `doc_template_fields` WHERE template_id = ? ORDER BY sort_order ASC");
    $fieldStmt->execute([$id]);
    $template['fields'] = $fieldStmt->fetchAll(PDO::FETCH_ASSOC);

    return $template;
}

function templateGetByCode(string $code): ?array
{
    global $pdo;

    $stmt = $pdo->prepare("SELECT id FROM `doc_templates` WHERE code = ? AND is_active = 1");
    $stmt->execute([$code]);
    $id = $stmt->fetchColumn();

    return $id === false ? null : templateGet((int)$id);
}

function templateList(array $filter = []): array
{
    global $pdo;

    $where = ['1=1'];
    $vals  = [];

    if (array_key_exists('is_active', $filter) && $filter['is_active'] !== null && $filter['is_active'] !== '') {
        $where[] = 'is_active = ?';
        $vals[]  = (int)$filter['is_active'];
    }

    $sql = "SELECT * FROM `doc_templates` WHERE " . implode(' AND ', $where) . " ORDER BY name_th ASC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * ข้อมูลแม่แบบเอกสารจริง 4 แบบ (F03 Task 3) — เนื้อหาเดียวกันนี้ใช้ทั้ง tools/seed_document_templates.php
 * (CLI) และ dbUpgradeApply() (/public/upgrade.php) เก็บไว้ที่นี่ที่เดียวกันตำแหน่งเดียว (DRY) แทนที่จะ
 * ก็อปเนื้อหา HTML ยาว ๆ ซ้ำสองที่
 */
function _documentTemplateSeedData(): array
{
    return [
        [
            'code'      => 'pr_form',
            'name_th'   => 'รายงานขอซื้อขอจ้าง',
            'body_html' => <<<'HTML'
<div style="font-family: 'TH Sarabun New', 'Sarabun', sans-serif; font-size: 16pt; line-height: 1.6;">
  <div style="text-align:center; margin-bottom: 1.5em;">
    <div style="font-size: 18pt; font-weight:bold;">บันทึกข้อความ</div>
    <div>รายงานขอซื้อขอจ้าง</div>
  </div>
  <table style="width:100%; margin-bottom:1em;">
    <tr><td style="width:50%;">เลขที่ {{doc_no}}</td><td style="text-align:right;">วันที่ {{request_date}}</td></tr>
  </table>
  <p>เรื่อง &nbsp; {{title}}</p>
  <p>เรียน &nbsp; ผู้อำนวยการโรงพยาบาล</p>
  <p style="text-indent:2em;">
    ด้วยกลุ่มงานพัสดุมีความประสงค์ขอซื้อ/ขอจ้างตามรายการดังต่อไปนี้ โดยวิธี {{procurement_method}}
    ผู้ขาย/ผู้รับจ้าง {{vendor_name}} รวมวงเงินประมาณการทั้งสิ้น {{total_amount}} บาท
    เหตุผลความจำเป็น: {{reason}}
  </p>
  <table style="width:100%; border-collapse:collapse; margin:1em 0;" border="1" cellpadding="6">
    <thead>
      <tr>
        <th style="width:5%;">ที่</th>
        <th>รายการ</th>
        <th style="width:12%;">จำนวน</th>
        <th style="width:10%;">หน่วย</th>
        <th style="width:15%;">ราคาต่อหน่วย</th>
        <th style="width:15%;">รวมเงิน</th>
      </tr>
    </thead>
    <tbody>
      {{#items}}
      <tr>
        <td style="text-align:center;">{{row_no}}</td>
        <td>{{item_name}}</td>
        <td style="text-align:right;">{{quantity}}</td>
        <td style="text-align:center;">{{unit}}</td>
        <td style="text-align:right;">{{estimated_unit_price}}</td>
        <td style="text-align:right;">{{estimated_total}}</td>
      </tr>
      {{/items}}
    </tbody>
  </table>
  <p style="text-indent:2em;">จึงเรียนมาเพื่อโปรดพิจารณาอนุมัติ</p>
  <table style="width:100%; margin-top:3em;">
    <tr>
      <td style="width:50%; text-align:center;">
        ลงชื่อ ......................................................<br>
        ( {{signer_officer_name}} )<br>
        {{signer_officer_position}}<br>
        ผู้เสนอ
      </td>
      <td style="width:50%; text-align:center;">
        ลงชื่อ ......................................................<br>
        ( {{signer_head_supply_name}} )<br>
        {{signer_head_supply_position}}<br>
        ผู้เห็นชอบ
      </td>
    </tr>
  </table>
</div>
HTML,
            'fields' => [
                ['field_key' => 'doc_no', 'label_th' => 'เลขที่เอกสาร'],
                ['field_key' => 'title', 'label_th' => 'ชื่อเรื่อง'],
                ['field_key' => 'procurement_method', 'label_th' => 'วิธีจัดซื้อจัดจ้าง'],
                ['field_key' => 'total_amount', 'label_th' => 'ยอดรวมประมาณการ'],
                ['field_key' => 'reason', 'label_th' => 'เหตุผลความจำเป็น'],
                ['field_key' => 'request_date', 'label_th' => 'วันที่'],
                ['field_key' => 'vendor_name', 'label_th' => 'ชื่อผู้ขาย/ผู้รับจ้าง'],
                ['field_key' => 'items', 'label_th' => 'รายการที่ขอซื้อขอจ้าง', 'is_loop' => true],
                ['field_key' => 'signer_officer_name', 'label_th' => 'ชื่อผู้เสนอ'],
                ['field_key' => 'signer_officer_position', 'label_th' => 'ตำแหน่งผู้เสนอ'],
                ['field_key' => 'signer_head_supply_name', 'label_th' => 'ชื่อผู้เห็นชอบ'],
                ['field_key' => 'signer_head_supply_position', 'label_th' => 'ตำแหน่งผู้เห็นชอบ'],
            ],
        ],
        [
            'code'      => 'committee_order',
            'name_th'   => 'คำสั่งแต่งตั้งคณะกรรมการ',
            'body_html' => <<<'HTML'
<div style="font-family: 'TH Sarabun New', 'Sarabun', sans-serif; font-size: 16pt; line-height: 1.6;">
  <div style="text-align:center; margin-bottom: 1.5em;">
    <div style="font-size: 18pt; font-weight:bold;">คำสั่ง{{hospital_name}}</div>
    <div>ที่ {{doc_no}}</div>
    <div style="margin-top:0.5em;">เรื่อง แต่งตั้ง{{committee_type}}</div>
  </div>
  <p style="text-indent:2em;">
    เพื่อให้การดำเนินงาน{{purpose}}เป็นไปด้วยความเรียบร้อยและถูกต้องตามระเบียบกระทรวงการคลัง
    ว่าด้วยการจัดซื้อจัดจ้างและการบริหารพัสดุภาครัฐ จึงแต่งตั้งคณะกรรมการดังรายชื่อต่อไปนี้
  </p>
  <table style="width:100%; border-collapse:collapse; margin:1em 0;" border="1" cellpadding="6">
    <thead>
      <tr>
        <th style="width:8%;">ที่</th>
        <th>ชื่อ-สกุล</th>
        <th style="width:25%;">ตำแหน่งในคณะกรรมการ</th>
      </tr>
    </thead>
    <tbody>
      {{#members}}
      <tr>
        <td style="text-align:center;">{{row_no}}</td>
        <td>{{fullname}}</td>
        <td style="text-align:center;">{{role_in_committee}}</td>
      </tr>
      {{/members}}
    </tbody>
  </table>
  <p style="text-indent:2em;">ทั้งนี้ ตั้งแต่วันที่ {{appointed_date}} เป็นต้นไป</p>
  <p style="text-indent:2em;">สั่ง ณ วันที่ {{appointed_date}}</p>
  <table style="width:100%; margin-top:3em;">
    <tr>
      <td style="width:100%; text-align:center;">
        ลงชื่อ ......................................................<br>
        ( {{signer_director_name}} )<br>
        {{signer_director_position}}
      </td>
    </tr>
  </table>
</div>
HTML,
            'fields' => [
                ['field_key' => 'hospital_name', 'label_th' => 'ชื่อหน่วยงาน/โรงพยาบาล'],
                ['field_key' => 'doc_no', 'label_th' => 'เลขที่คำสั่ง'],
                ['field_key' => 'committee_type', 'label_th' => 'ประเภทคณะกรรมการ'],
                ['field_key' => 'purpose', 'label_th' => 'วัตถุประสงค์'],
                ['field_key' => 'appointed_date', 'label_th' => 'วันที่แต่งตั้ง'],
                ['field_key' => 'members', 'label_th' => 'รายชื่อกรรมการ', 'is_loop' => true],
                ['field_key' => 'signer_director_name', 'label_th' => 'ชื่อผู้ลงนามคำสั่ง'],
                ['field_key' => 'signer_director_position', 'label_th' => 'ตำแหน่งผู้ลงนามคำสั่ง'],
            ],
        ],
        [
            'code'      => 'tor_form',
            'name_th'   => 'ขอบเขตของงาน (TOR)',
            'body_html' => <<<'HTML'
<div style="font-family: 'TH Sarabun New', 'Sarabun', sans-serif; font-size: 16pt; line-height: 1.6;">
  <div style="text-align:center; margin-bottom: 1.5em;">
    <div style="font-size: 18pt; font-weight:bold;">ขอบเขตของงาน (Terms of Reference)</div>
    <div>เลขที่ {{doc_no}}</div>
  </div>
  <p>ชื่อโครงการ &nbsp; {{title}}</p>
  <p>วันที่จัดทำ &nbsp; {{prepared_date}}</p>
  <p style="margin-top:1em;">รายละเอียดขอบเขตของงาน/คุณลักษณะเฉพาะ</p>
  <table style="width:100%; border-collapse:collapse; margin:1em 0;" border="1" cellpadding="6">
    <thead>
      <tr>
        <th style="width:8%;">ข้อที่</th>
        <th>รายละเอียด</th>
        <th style="width:12%;">จำนวน</th>
        <th style="width:12%;">หน่วย</th>
      </tr>
    </thead>
    <tbody>
      {{#specs}}
      <tr>
        <td style="text-align:center;">{{spec_no}}</td>
        <td>{{description}}</td>
        <td style="text-align:right;">{{quantity}}</td>
        <td style="text-align:center;">{{unit}}</td>
      </tr>
      {{/specs}}
    </tbody>
  </table>
  <table style="width:100%; margin-top:3em;">
    <tr>
      <td style="width:50%; text-align:center;">
        ลงชื่อ ......................................................<br>
        ( {{signer_officer_name}} )<br>
        {{signer_officer_position}}<br>
        ผู้จัดทำ
      </td>
      <td style="width:50%; text-align:center;">
        ลงชื่อ ......................................................<br>
        ( {{signer_head_supply_name}} )<br>
        {{signer_head_supply_position}}<br>
        ผู้เห็นชอบ
      </td>
    </tr>
  </table>
</div>
HTML,
            'fields' => [
                ['field_key' => 'doc_no', 'label_th' => 'เลขที่เอกสาร'],
                ['field_key' => 'title', 'label_th' => 'ชื่อโครงการ'],
                ['field_key' => 'prepared_date', 'label_th' => 'วันที่จัดทำ'],
                ['field_key' => 'specs', 'label_th' => 'รายการขอบเขตของงาน', 'is_loop' => true],
                ['field_key' => 'signer_officer_name', 'label_th' => 'ชื่อผู้จัดทำ'],
                ['field_key' => 'signer_officer_position', 'label_th' => 'ตำแหน่งผู้จัดทำ'],
                ['field_key' => 'signer_head_supply_name', 'label_th' => 'ชื่อผู้เห็นชอบ'],
                ['field_key' => 'signer_head_supply_position', 'label_th' => 'ตำแหน่งผู้เห็นชอบ'],
            ],
        ],
        [
            'code'      => 'contract_form',
            'name_th'   => 'สัญญา',
            'body_html' => <<<'HTML'
<div style="font-family: 'TH Sarabun New', 'Sarabun', sans-serif; font-size: 16pt; line-height: 1.6;">
  <div style="text-align:center; margin-bottom: 1.5em;">
    <div style="font-size: 18pt; font-weight:bold;">{{contract_type}}</div>
    <div>เลขที่ {{doc_no}}</div>
  </div>
  <p style="text-indent:2em;">
    สัญญาฉบับนี้ทำขึ้นระหว่าง{{hospital_name}} กับ {{vendor_name}} ("ผู้รับจ้าง/ผู้ขาย")
    สำหรับงาน {{title}} มูลค่ารวม {{amount}} บาท
    หักภาษี ณ ที่จ่าย ร้อยละ {{wht_rate}} เป็นเงิน {{wht_amount}} บาท
    กำหนดส่งมอบงานภายในวันที่ {{deadline_date}} รับประกันผลงานเป็นระยะเวลา {{warranty_months}} เดือน
    หากส่งมอบล่าช้ากว่ากำหนด คู่สัญญายินยอมเสียค่าปรับในอัตราร้อยละ {{fine_rate}} ของวงเงินตามสัญญาต่อวัน
  </p>
  <p style="margin-top:1em;">งวดการชำระเงิน</p>
  <table style="width:100%; border-collapse:collapse; margin:1em 0;" border="1" cellpadding="6">
    <thead>
      <tr>
        <th style="width:12%;">งวดที่</th>
        <th style="width:20%;">ร้อยละ</th>
        <th style="width:28%;">จำนวนเงิน</th>
        <th>กำหนดส่งมอบ</th>
      </tr>
    </thead>
    <tbody>
      {{#milestones}}
      <tr>
        <td style="text-align:center;">{{milestone_no}}</td>
        <td style="text-align:right;">{{percent}}%</td>
        <td style="text-align:right;">{{amount}}</td>
        <td style="text-align:center;">{{due_date}}</td>
      </tr>
      {{/milestones}}
    </tbody>
  </table>
  <p style="text-indent:2em;">
    คู่สัญญาทั้งสองฝ่ายได้อ่านและเข้าใจข้อความในสัญญานี้โดยตลอดแล้ว จึงลงลายมือชื่อไว้เป็นหลักฐาน
  </p>
  <table style="width:100%; margin-top:3em;">
    <tr>
      <td style="width:50%; text-align:center;">
        ลงชื่อ ......................................................ผู้ว่าจ้าง<br>
        ( {{signer_head_supply_name}} )<br>
        {{signer_head_supply_position}}
      </td>
      <td style="width:50%; text-align:center;">
        ลงชื่อ ......................................................ผู้รับจ้าง<br>
        ( {{vendor_name}} )
      </td>
    </tr>
  </table>
</div>
HTML,
            'fields' => [
                ['field_key' => 'hospital_name', 'label_th' => 'ชื่อหน่วยงาน/โรงพยาบาล'],
                ['field_key' => 'doc_no', 'label_th' => 'เลขที่สัญญา'],
                ['field_key' => 'contract_type', 'label_th' => 'ประเภทสัญญา'],
                ['field_key' => 'title', 'label_th' => 'ชื่องาน'],
                ['field_key' => 'vendor_name', 'label_th' => 'ชื่อผู้รับจ้าง/ผู้ขาย'],
                ['field_key' => 'amount', 'label_th' => 'มูลค่าสัญญา'],
                ['field_key' => 'wht_rate', 'label_th' => 'อัตราภาษีหัก ณ ที่จ่าย'],
                ['field_key' => 'wht_amount', 'label_th' => 'จำนวนภาษีหัก ณ ที่จ่าย'],
                ['field_key' => 'fine_rate', 'label_th' => 'อัตราค่าปรับต่อวัน'],
                ['field_key' => 'deadline_date', 'label_th' => 'วันครบกำหนดส่งมอบ'],
                ['field_key' => 'warranty_months', 'label_th' => 'ระยะเวลารับประกัน (เดือน)'],
                ['field_key' => 'milestones', 'label_th' => 'งวดการชำระเงิน', 'is_loop' => true],
                ['field_key' => 'signer_head_supply_name', 'label_th' => 'ชื่อผู้ว่าจ้าง'],
                ['field_key' => 'signer_head_supply_position', 'label_th' => 'ตำแหน่งผู้ว่าจ้าง'],
            ],
        ],
    ];
}

/**
 * สร้างแม่แบบเอกสารจริง 4 แบบถ้ายังไม่มี (idempotent, ตรวจด้วย templateGetByCode() ทีละแบบ) —
 * ใช้ร่วมกันทั้ง tools/seed_document_templates.php (CLI) และ dbUpgradeApply() (/public/upgrade.php)
 *
 * @return array{applied: string[], skipped: string[]} รหัสแม่แบบที่สร้างใหม่ / ที่ข้ามเพราะมีอยู่แล้ว
 */
function seedDocumentTemplates(): array
{
    $applied = [];
    $skipped = [];

    foreach (_documentTemplateSeedData() as $tpl) {
        $existing = templateGetByCode($tpl['code']);
        if ($existing !== null) {
            $skipped[] = $tpl['code'];
            continue;
        }

        $id = createTemplate([
            'code'       => $tpl['code'],
            'name_th'    => $tpl['name_th'],
            'paper_size' => 'A4',
            'body_html'  => $tpl['body_html'],
        ]);

        foreach ($tpl['fields'] as $field) {
            addTemplateField($id, $field);
        }

        $applied[] = $tpl['code'];
    }

    return ['applied' => $applied, 'skipped' => $skipped];
}
