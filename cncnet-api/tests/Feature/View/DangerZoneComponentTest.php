<?php

namespace Tests\Feature\View;

use Tests\TestCase;

class DangerZoneComponentTest extends TestCase
{
    public function test_it_renders_the_container_heading_icon_and_slot_after_the_heading(): void
    {
        $view = $this->blade('<x-danger-zone title="Danger zone" id="danger_zone" class="mb-5"><p>Slot body</p></x-danger-zone>');

        $view->assertSee('class="danger-zone mb-5"', false);
        $view->assertSee('id="danger_zone"', false);
        $view->assertSee('<h4 class="danger-zone-title">', false);
        $view->assertSee('<span class="material-symbols-outlined danger-zone-icon" aria-hidden="true">warning</span>', false);
        $view->assertSeeInOrder(['danger-zone-title', 'Danger zone', 'Slot body'], false);
    }

    public function test_it_renders_the_default_class_when_no_extra_attributes_are_given(): void
    {
        $this->blade('<x-danger-zone title="T">x</x-danger-zone>')->assertSee('<section class="danger-zone">', false);
    }
}
