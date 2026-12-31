<?php

namespace Victual\Controllers;

use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\ResponseInterface as Response;
use Victual\Controllers\Users\LabelPermissions;

class LabelPrintJobsController extends BaseController
{
    public function Index(Request $request, Response $response, array $args)
    {
        LabelPermissions::Check($request, LabelPermissions::MONITOR_READS);
        return $this->RenderPage($response, 'labelprintjobs');
    }

    public function Printers(Request $request, Response $response, array $args)
    {
        LabelPermissions::Check($request, LabelPermissions::PRINTER_READS);
        return $this->RenderPage($response, 'labelprinters');
    }
}
