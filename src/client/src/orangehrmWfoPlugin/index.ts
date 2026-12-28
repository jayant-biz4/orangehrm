/**
 * OrangeHRM is a comprehensive Human Resource Management (HRM) System that captures
 * all the essential functionalities required for any enterprise.
 * Copyright (C) 2006 OrangeHRM Inc., http://www.orangehrm.com
 *
 * OrangeHRM is free software: you can redistribute it and/or modify it under the terms of
 * the GNU General Public License as published by the Free Software Foundation, either
 * version 3 of the License, or (at your option) any later version.
 *
 * OrangeHRM is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY;
 * without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 * See the GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along with OrangeHRM.
 * If not, see <https://www.gnu.org/licenses/>.
 */

// Fork patch (WFO)
import './styles/wfo-global.scss';
import MyWfo from './pages/MyWfo.vue';
import ApplyException from './pages/ApplyException.vue';
import Requests from './pages/Requests.vue';
import DailyReport from './pages/DailyReport.vue';
import ComplianceReport from './pages/ComplianceReport.vue';
import BulkAssignments from './pages/BulkAssignments.vue';
import PolicyAssignments from './pages/PolicyAssignments.vue';
import Schedules from './pages/Schedules.vue';
import ScheduleUploadDetail from './pages/ScheduleUploadDetail.vue';
import NeedsSetup from './pages/NeedsSetup.vue';
import HrTeam from './pages/HrTeam.vue';
import Policies from './pages/Policies.vue';
import Settings from './pages/Settings.vue';
import ApplyAssignmentRules from './pages/ApplyAssignmentRules.vue';

export default {
  'wfo-my-wfo': MyWfo,
  'wfo-apply-exception': ApplyException,
  'wfo-requests': Requests,
  'wfo-daily-report': DailyReport,
  'wfo-compliance-report': ComplianceReport,
  'wfo-policy-assignments': PolicyAssignments,
  'wfo-bulk-assignments': BulkAssignments,
  'wfo-schedules': Schedules,
  'wfo-schedule-upload': ScheduleUploadDetail,
  'wfo-needs-setup': NeedsSetup,
  'wfo-hr-team': HrTeam,
  'wfo-policies': Policies,
  'wfo-settings': Settings,
  'wfo-apply-assignment-rules': ApplyAssignmentRules,
};
