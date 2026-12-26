<?php
/**
 * src/palette.php — Single Source of Truth สำหรับโทนสี (Palette) ทั้งระบบ
 *
 * ใช้ร่วมกันระหว่าง:
 * - public/settings.php   (แอดมินตั้งโทนสีเริ่มต้นของโรงพยาบาลลง DB: settings.default_palette)
 * - src/header.php        (Dropdown สลับโทนสีเฉพาะเครื่องผู้ใช้ผ่าน localStorage; ถ้ายังไม่เลือกจะยึดค่าจาก DB)
 * - src/auth_layout.php   (หน้า login/register/2FA ใช้ค่าเริ่มต้นเดียวกัน)
 * - public/assets/css/tokens.css (นิยาม CSS token Light/Dark ครบทุกโทน)
 */

if (!function_exists('getAvailablePalettes')) {
    /**
     * รายการโทนสีทั้งหมดที่รองรับใน tokens.css
     *
     * @return array<string, array{name: string, desc: string, primary: string, accent: string}>
     */
    function getAvailablePalettes(): array
    {
        return [
            'harmony' => [
                'name'    => 'Aqua Gold',
                'desc'    => 'ฟ้าเขียว-ทอง (ค่าเริ่มต้น)',
                'primary' => '#14626B',
                'accent'  => '#B8892F',
            ],
            'emerald' => [
                'name'    => 'Emerald Gold',
                'desc'    => 'เขียวมรกต-ทอง',
                'primary' => '#047857',
                'accent'  => '#B8892F',
            ],
            'ocean' => [
                'name'    => 'Ocean Blue',
                'desc'    => 'น้ำเงิน-ฟ้า',
                'primary' => '#0C4A6E',
                'accent'  => '#0EA5E9',
            ],
            'slate' => [
                'name'    => 'Slate Indigo',
                'desc'    => 'กรมท่า-คราม',
                'primary' => '#1E293B',
                'accent'  => '#6366F1',
            ],
            'royal' => [
                'name'    => 'Royal Violet',
                'desc'    => 'ม่วง-ลาเวนเดอร์',
                'primary' => '#581C87',
                'accent'  => '#A855F7',
            ],
        ];
    }
}

if (!function_exists('getDefaultPalette')) {
    /**
     * อ่านโทนสีเริ่มต้นของโรงพยาบาลจาก DB (fallback = 'harmony')
     */
    function getDefaultPalette(): string
    {
        $palettes = getAvailablePalettes();
        $val = 'harmony';
        if (function_exists('getSetting')) {
            try {
                $val = (string)getSetting('default_palette', 'harmony');
            } catch (Throwable $e) {
                $val = 'harmony';
            }
        }
        return isset($palettes[$val]) ? $val : 'harmony';
    }
}
