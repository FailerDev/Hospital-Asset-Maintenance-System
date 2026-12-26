<?php
/**
 * src/modules/documents/template_engine.php
 *
 * พาร์เซอร์ placeholder สำหรับแม่แบบเอกสาร — F01, เฟส 5 ส่วนที่ 1
 *
 * ฟังก์ชันบริสุทธิ์ (pure function) ทั้งไฟล์ ไม่แตะฐานข้อมูลเลย รับ HTML แม่แบบ + ข้อมูล คืน HTML
 * ที่ render แล้ว หรือโยน exception — เขียนเองทั้งหมดไม่ใช้ library ภายนอก (Global Constraint)
 *
 * ไวยากรณ์ที่รองรับ:
 *   {{field}}          ค่าเดี่ยว — แทนด้วยค่าจาก $data['field'] ผ่าน htmlspecialchars() เสมอ
 *   {{#items}}...{{/items}}   วนซ้ำ — $data['items'] ต้องเป็น list ของ array แต่ละแถว
 *                              เนื้อหาภายใน block แทนค่าจากแต่ละแถว ไม่ใช่ $data ระดับบนสุด
 *
 * ไม่รองรับ: loop ซ้อนกัน (nested loop), เงื่อนไข {{#if}} — YAGNI ไม่มีแม่แบบไหนต้องใช้ตอนนี้
 * (ดูเหตุผลเต็มใน Doc/superpowers/specs/2026-09-18-document-template-engine-design.md หัวข้อ 4)
 */

/**
 * Render แม่แบบเอกสารด้วยข้อมูลที่ให้มา — fail-loud ทันทีที่พบ placeholder ที่ไม่มีข้อมูลรองรับ
 * (ไม่แทนด้วยค่าว่างเงียบ ๆ เพราะเอกสารราชการที่มีช่องว่างผิดที่เป็นความเสี่ยงร้ายแรงกว่า error)
 */
function renderTemplate(string $bodyHtml, array $data): string
{
    $loopPattern = '/\{\{#([a-zA-Z0-9_]+)\}\}(.*?)\{\{\/\1\}\}/s';
    $sentinelPrefix = '__KNHRE_LOOP_' . bin2hex(random_bytes(8)) . '_';
    $loopSlots = [];
    $slotIndex = 0;

    // 1. เรนเดอร์บล็อกวนซ้ำแต่ละอันแยกต่างหาก แล้วแทนด้วย sentinel ชั่วคราวก่อน —
    //    ป้องกันไม่ให้ค่าข้อมูลที่แทนลงในแถววนซ้ำ (เช่น item_name ที่มี "{{...}}")
    //    ถูกนำกลับมา parse ซ้ำเป็น placeholder ระดับบนในรอบถัดไป (template injection / DoS)
    $outerWithTokens = preg_replace_callback($loopPattern, function (array $matches) use ($data, $sentinelPrefix, &$loopSlots, &$slotIndex): string {
        $key = $matches[1];
        $innerTemplate = $matches[2];

        if (strpos($innerTemplate, '{{#') !== false) {
            throw new InvalidArgumentException(
                "แม่แบบมีการวนซ้ำซ้อนกันภายใน \"{$key}\" ซึ่งไม่รองรับ — รองรับแค่การวนซ้ำระดับเดียว"
            );
        }

        if (!array_key_exists($key, $data)) {
            throw new InvalidArgumentException("ไม่พบตัวแปรวนซ้ำ \"{$key}\" ในข้อมูลที่ส่งมา");
        }
        if (!is_array($data[$key])) {
            throw new InvalidArgumentException("ตัวแปร \"{$key}\" ต้องเป็นชุดข้อมูล (array) สำหรับวนซ้ำ ไม่ใช่ค่าเดี่ยว");
        }

        $rendered = '';
        foreach ($data[$key] as $rowIndex => $row) {
            if (!is_array($row)) {
                throw new InvalidArgumentException("แถวที่ {$rowIndex} ของ \"{$key}\" ไม่ใช่ array ของฟิลด์");
            }
            $rendered .= _renderSingleFields($innerTemplate, $row);
        }

        $token = $sentinelPrefix . ($slotIndex++) . '__';
        $loopSlots[$token] = $rendered;
        return $token;
    }, $bodyHtml);

    // ตรวจหาแท็กวนซ้ำที่เปิด/ปิดไม่ครบคู่ในระดับบน
    if (preg_match('/\{\{[#\/]([a-zA-Z0-9_]+)\}\}/', $outerWithTokens, $stray)) {
        throw new InvalidArgumentException(
            "แม่แบบมีแท็กวนซ้ำเปิด/ปิดไม่ครบคู่สำหรับ \"{$stray[1]}\""
        );
    }

    // 2. แทนค่า placeholder เดี่ยวเฉพาะส่วนภายนอกบล็อกวนซ้ำเท่านั้น (single pass)
    $renderedOuter = _renderSingleFields($outerWithTokens, $data);

    // 3. นำผลลัพธ์บล็อกวนซ้ำที่เรนเดอร์ไว้แล้วกลับเข้าตำแหน่ง sentinel โดยไม่ parse ซ้ำอีก
    return $loopSlots ? strtr($renderedOuter, $loopSlots) : $renderedOuter;
}

/**
 * ตรวจไวยากรณ์ placeholder ของแม่แบบก่อนบันทึก (กันแท็กวนซ้ำเปิด/ปิดไม่ครบคู่หรือซ้อนกัน)
 * หากส่ง $registeredFields (แถวจาก doc_template_fields) จะตรวจชื่อตัวแปรระดับบนกับฟิลด์ที่ลงทะเบียนด้วย
 */
function validateTemplateSyntax(string $bodyHtml, array $registeredFields = []): void
{
    $loopPattern = '/\{\{#([a-zA-Z0-9_]+)\}\}(.*?)\{\{\/\1\}\}/s';
    $loopKeysUsed = [];

    $outerOnly = preg_replace_callback($loopPattern, function (array $matches) use (&$loopKeysUsed): string {
        $key = $matches[1];
        $inner = $matches[2];
        if (strpos($inner, '{{#') !== false) {
            throw new InvalidArgumentException(
                "แม่แบบมีการวนซ้ำซ้อนกันภายใน \"{$key}\" ซึ่งไม่รองรับ — รองรับแค่การวนซ้ำระดับเดียว"
            );
        }
        $loopKeysUsed[] = $key;
        return '';
    }, $bodyHtml);

    if (preg_match('/\{\{[#\/]([a-zA-Z0-9_]+)\}\}/', $outerOnly, $stray)) {
        throw new InvalidArgumentException(
            "แท็กวนซ้ำเปิด/ปิดไม่ครบคู่สำหรับ \"{$stray[1]}\" กรุณาตรวจสอบ {{#{$stray[1]}}}...{{/{$stray[1]}}}"
        );
    }

    if ($registeredFields) {
        $scalarAllowed = ['hospital_name' => true];
        $loopAllowed = [];
        foreach ($registeredFields as $f) {
            $k = (string)($f['field_key'] ?? '');
            if ($k === '') {
                continue;
            }
            if (!empty($f['is_loop'])) {
                $loopAllowed[$k] = true;
            } else {
                $scalarAllowed[$k] = true;
            }
        }

        foreach ($loopKeysUsed as $lk) {
            if (!isset($loopAllowed[$lk])) {
                throw new InvalidArgumentException(
                    "ตัวแปรวนซ้ำ \"{{#{$lk}}}\" ยังไม่ได้ลงทะเบียนเป็นฟิลด์วนซ้ำ (loop) ในแม่แบบนี้"
                );
            }
        }

        if (preg_match_all('/\{\{([a-zA-Z0-9_]+)\}\}/', $outerOnly, $scalarMatches)) {
            foreach (array_unique($scalarMatches[1]) as $sk) {
                if (isset($loopAllowed[$sk])) {
                    throw new InvalidArgumentException(
                        "\"{$sk}\" เป็นฟิลด์วนซ้ำ ต้องใช้รูปแบบ {{#{$sk}}}...{{/{$sk}}} ไม่ใช่ {{{$sk}}}"
                    );
                }
                if (!isset($scalarAllowed[$sk])) {
                    throw new InvalidArgumentException(
                        "placeholder \"{{{$sk}}}\" ยังไม่ได้ลงทะเบียนในฟิลด์ของแม่แบบนี้"
                    );
                }
            }
        }
    }
}

/**
 * แทนค่า placeholder เดี่ยว {{field}} ในข้อความที่ให้มา — ใช้ทั้งระดับบนสุดของแม่แบบและภายใน
 * แต่ละแถวของ loop (เรียกจาก renderTemplate() เท่านั้น ไม่ใช่จุดเข้าใช้งานสาธารณะ)
 */
function _renderSingleFields(string $template, array $data): string
{
    return preg_replace_callback('/\{\{([a-zA-Z0-9_]+)\}\}/', function (array $matches) use ($data): string {
        $key = $matches[1];

        if (!array_key_exists($key, $data)) {
            throw new InvalidArgumentException("ไม่พบ placeholder \"{$key}\" ในข้อมูลที่ส่งมา");
        }

        $value = $data[$key];
        if (is_array($value)) {
            throw new InvalidArgumentException(
                "\"{$key}\" เป็นชุดข้อมูล (array) ใช้เป็น placeholder เดี่ยวไม่ได้ ต้องใช้ {{#{$key}}}...{{/{$key}}}"
            );
        }

        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }, $template);
}
