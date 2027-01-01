<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\JurnalDetailHelpers;
use App\Http\Controllers\Admin\Concerns\JurnalMonitoringHelpers;
use App\Http\Controllers\Admin\Concerns\JurnalRekapHelpers;
use App\Http\Controllers\Admin\Concerns\JurnalRekapKelasHelpers;
use App\Http\Controllers\BaseController;
use App\Models\DashboardModel;
use App\Models\ElearningModel;
use App\Models\JurnalGuruModel;
use App\Models\PiketModel;

class JurnalController extends BaseController
{
    use JurnalDetailHelpers;
    use JurnalMonitoringHelpers;
    use JurnalRekapHelpers;
    use JurnalRekapKelasHelpers;

    protected DashboardModel $dashboardModel;

    protected ElearningModel $elearningModel;

    protected JurnalGuruModel $jurnalModel;

    protected PiketModel $piketModel;

    public function __construct()
    {
        parent::__construct();
        $this->dashboardModel = new DashboardModel;
        $this->elearningModel = new ElearningModel;
        $this->jurnalModel = new JurnalGuruModel;
        $this->piketModel = new PiketModel;
    }
}
