<?php

namespace Database\Seeders\M13;

use Illuminate\Database\Seeder;

use Illuminate\Support\Facades\DB;

use Illuminate\Support\Facades\Lang;

use RuntimeException;


/**
 * M13.1 Help Text Content Authoring (English).
 *
 * The seeder does not modify schema or catalog rows. It verifies that all 141
 * flinkiso.help.* keys are present and non-empty in lang/en/flinkiso.php and
 * reports the loaded count. Idempotent + transactional.
 */
class HelpTextSeeder extends Seeder
{
    /** @var list<string> */
    public const TECHNICAL_KEYS = [
        'common_due_date',
        'common_responsible_person',
        'common_status',
        'common_approval_date',
        'common_approved_by',
        'common_review_date',
        'common_reviewed_by',
        'common_created_date',
        'common_created_by',
        'common_version',
        'common_effective_date',
        'common_expiry_date',
        'common_department',
        'common_process',
        'common_risk_level',
        'ctx_org_name',
        'ctx_org_context',
        'ctx_interest_party_register',
        'ctx_internal_issues',
        'ctx_external_issues',
        'ctx_qms_scope',
        'lead_policy_statement',
        'lead_management_commitment',
        'lead_roles_responsibilities',
        'lead_customer_focus',
        'plan_risk_register',
        'plan_opportunity_register',
        'plan_quality_objective',
        'plan_objective_measure',
        'plan_objective_target',
        'plan_objective_due_date',
        'plan_change_request',
        'plan_change_impact',
        'res_resource_type',
        'res_resource_name',
        'res_capacity_plan',
        'res_infrastructure_list',
        'res_environment_conditions',
        'mon_equipment_id',
        'mon_equipment_name',
        'mon_calibration_date',
        'mon_calibration_result',
        'mon_next_calibration_date',
        'comp_role_title',
        'comp_required_competence',
        'comp_training_required',
        'comp_evidence_attachment',
        'comp_evaluation_date',
        'comp_awareness_statement',
        'comp_communication_plan',
        'qms_doc_title',
        'qms_doc_code',
        'qms_doc_type',
        'qms_doc_location',
        'qms_doc_retention_period',
        'qms_doc_confidentiality',
        'qms_doc_revision_history',
        'qms_doc_change_reason',
        'qms_doc_attachment',
        'qms_doc_related_process',
        'ops_process_name',
        'ops_process_inputs',
        'ops_process_outputs',
        'ops_control_criteria',
        'ops_acceptance_criteria',
        'ops_resource_requirements',
        'ops_change_control',
        'ext_supplier_name',
        'ext_supplier_code',
        'ext_supplier_type',
        'ext_service_scope',
        'ext_evaluation_criteria',
        'ext_approval_status',
        'ext_contract_reference',
        'ext_performance_review_date',
        'svc_service_name',
        'svc_service_code',
        'svc_delivery_process',
        'svc_work_instruction_ref',
        'svc_identification_method',
        'svc_traceability_required',
        'svc_customer_property',
        'svc_post_delivery_activity',
        'nc_reference',
        'nc_description',
        'nc_detected_date',
        'nc_source',
        'nc_disposition',
        'nc_correction_action',
        'nc_verification_result',
        'perf_metric_name',
        'perf_metric_value',
        'perf_metric_unit',
        'perf_measurement_date',
        'perf_target_value',
        'perf_trend',
        'perf_customer_satisfaction_score',
        'perf_analysis_conclusion',
        'aud_audit_id',
        'aud_audit_date',
        'aud_audit_scope',
        'aud_audit_criteria',
        'aud_lead_auditor',
        'aud_audit_findings',
        'aud_finding_classification',
        'aud_audit_report_attachment',
        'mgmt_review_date',
        'mgmt_review_chair',
        'mgmt_review_inputs',
        'mgmt_review_outputs',
        'mgmt_decisions',
        'mgmt_actions_due_date',
        'mgmt_review_status',
        'ca_reference',
        'ca_problem_description',
        'ca_root_cause',
        'ca_immediate_action',
        'ca_corrective_action',
        'ca_effectiveness_check',
        'env_aspect_name',
        'env_aspect_activity',
        'env_aspect_aspect_type',
        'env_aspect_impact_description',
        'env_aspect_impact_severity',
        'env_aspect_condition',
        'env_aspect_frequency',
        'env_aspect_significance_score',
        'env_aspect_significant',
        'env_aspect_legal_requirement',
        'env_aspect_control_measure',
        'env_aspect_operational_control',
        'env_aspect_monitoring_method',
        'env_aspect_emergency_plan_ref',
        'compenv_requirement_source',
        'compenv_legal_reference',
        'compenv_compliance_status',
        'compenv_evaluation_date',
        'compenv_evaluator',
        'compenv_evidence_attachment',
        'compenv_noncompliance_action',
        'compenv_next_review_date',
    ];

    public const HELP_COUNT = 141;

    public function run(): void
    {
        DB::transaction(function (): void {
            $loaded = [];

            foreach (self::TECHNICAL_KEYS as $technicalKey) {
                $key = 'flinkiso.help.' . $technicalKey;

                if (!Lang::has($key)) {
                    throw new RuntimeException("M13.1 missing help key: {$key}");
                }

                $value = Lang::get($key);
                if (!is_string($value) || trim($value) === '') {
                    throw new RuntimeException("M13.1 empty help text: {$key}");
                }

                $loaded[$technicalKey] = $value;
            }

            if (count($loaded) !== self::HELP_COUNT) {
                throw new RuntimeException(sprintf('M13.1 expected %d help texts, loaded %d.', self::HELP_COUNT, count($loaded)));
            }

            $message = sprintf('M13.1 help texts loaded: %d', count($loaded));
            if ($this->command) { $this->command->info($message); } else { logger()->info($message); }
        });
    }
}
