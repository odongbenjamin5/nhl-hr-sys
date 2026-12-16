<?php

use PHPUnit\Framework\TestCase;

final class SidebarMenuVisibilitySettingsTest extends TestCase
{
    public function testVisibilityInputsSubmitIndependentFalseValuesWithoutDisablingChildren(): void
    {
        $page = file_get_contents(__DIR__ . '/../../public/settings/sidebar-menu.php');

        self::assertIsString($page);
        self::assertStringContainsString('name="visible[<?=e($section[\'key\'])?>]" value="0"', $page);
        self::assertStringContainsString('name="visible[<?=e($item[\'key\'])?>]" value="0"', $page);
        self::assertStringNotContainsString('child.disabled', $page);
        self::assertStringNotContainsString('disabled=!parent.checked', $page);
        self::assertStringContainsString("!empty(\$submitted[\$section['key']])", $page);
        self::assertStringContainsString("!empty(\$submitted[\$item['key']])", $page);
    }

    public function testHiddenAndCheckedInputsResolveToTheCheckboxState(): void
    {
        parse_str(
            'visible%5Borganization%5D=0&visible%5Borganization%5D=1'
            . '&visible%5Borganization.departments%5D=0',
            $submitted
        );

        self::assertSame('1', $submitted['visible']['organization']);
        self::assertSame('0', $submitted['visible']['organization.departments']);
    }
}
