<?php

namespace App\Mcp\Tools;

use App\Mcp\ToolGroup;
use App\Mcp\Tools\Serverless\DeployServerlessApp;
use App\Mcp\Tools\Serverless\GetServerlessApp;
use App\Mcp\Tools\Serverless\ListServerlessApps;
use App\Mcp\Tools\Serverless\RollbackServerlessApp;

final class ServerlessTools implements ToolGroup
{
    public static function tools(): array
    {
        return [
            ListServerlessApps::class,
            GetServerlessApp::class,
            DeployServerlessApp::class,
            RollbackServerlessApp::class,
        ];
    }
}
