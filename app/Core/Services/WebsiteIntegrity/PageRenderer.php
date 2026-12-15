<?php

namespace App\Core\Services\WebsiteIntegrity;

/**
 * Renders public pages in an isolated browser and returns what the server delivered and what the
 * rendered document contains. Implementations must treat pages as untrusted.
 */
interface PageRenderer
{
    public function render(RenderJob $job): RenderBatch;
}
