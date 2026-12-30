<?php
// Pages in this folder are shared by the Departmental Project Coordinator (DPC) and the
// Head of Department (HOD). Each one is opened through a small wrapper, for example
// department_project_coordinator/dpc_manage_panels.php or hod/hod_manage_panels.php,
// which sets PV_COORD_ROLE and then loads the shared page. Fix a page here once and
// both roles get the fix.
if (!defined('PV_COORD_ROLE') || !in_array(PV_COORD_ROLE, ['dpc', 'hod'], true)) {
    http_response_code(404);
    exit;
}
if (!defined('PV_COORD_PREFIX')) {
    define('PV_COORD_PREFIX', PV_COORD_ROLE . '_');                 // sibling page links: dpc_ / hod_
    define('PV_COORD_LABEL', strtoupper(PV_COORD_ROLE));            // short label: DPC / HOD
    define('PV_COORD_TITLE', PV_COORD_ROLE === 'hod' ? 'Head of Department' : 'Departmental Project Coordinator');
}
