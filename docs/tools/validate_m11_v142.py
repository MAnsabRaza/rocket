#!/usr/bin/env python3
"""Validate the M11 v1.4.2 client-review corrections deliverables.

Usage (from the repository root):
    python3 docs/tools/validate_m11_v141.py
    /path/to/venv/bin/python docs/tools/validate_m11_v141.py --report docs/evidence/M11_Point9_Validation_Report.md

The script checks internal consistency between:
  - docs/M11_Field_Dictionary_v1.4.2.csv
  - docs/M11_ISO_Catalog_Matrix_v1.4.2_Complete.docx
  - docs/schemas/*.json
  - docs/M11_Greek_Coverage_Manifest_v1.4.2.csv
  - docs/iso-catalog/validation-rules.v1.3.1.yaml
  - docs/iso-catalog/roles-permissions.v1.2.0.md
  - lang/{en,el}/iso_content.php

Exit code 0 means every check passed. Exit code 1 means at least one check failed.
"""

from __future__ import annotations

import argparse
import csv
import json
import re
import sys
import zipfile
from collections import Counter
from pathlib import Path

DOCS = Path(__file__).resolve().parents[1]
ROOT = DOCS.parent
CSV_PATH = DOCS / "M11_Field_Dictionary_v1.4.2.csv"
DOCX_PATH = DOCS / "M11_ISO_Catalog_Matrix_v1.4.2_Complete.docx"
MANIFEST_PATH = DOCS / "M11_Greek_Coverage_Manifest_v1.4.2.csv"
YAML_PATH = DOCS / "iso-catalog" / "validation-rules.v1.3.1.yaml"
ROLES_PATH = DOCS / "iso-catalog" / "roles-permissions.v1.2.0.md"
SCHEMA_DIR = DOCS / "schemas"
EL_LANG = ROOT / "lang" / "el" / "iso_content.php"
EN_LANG = ROOT / "lang" / "en" / "iso_content.php"

RESULTS: list[tuple[bool, str, str]] = []


def check(name: str, ok: bool, detail: str = "") -> None:
    RESULTS.append((bool(ok), name, detail))
    print(("PASS " if ok else "FAIL ") + name + ((" — " + detail) if detail else ""))


def load_csv() -> list[dict[str, str]]:
    with CSV_PATH.open(encoding="utf-8-sig", newline="") as fh:
        return list(csv.DictReader(fh))


def load_json_params(row: dict[str, str]) -> dict:
    raw = (row.get("validation_parameters") or "").strip()
    return json.loads(raw) if raw else {}


def php_keys(path: Path) -> dict[str, str]:
    if not path.exists():
        return {}
    text = path.read_text(encoding="utf-8")
    return dict(re.findall(r"'([^']+)'\s*=>\s*'([^']*)'", text))


def docx_text(path: Path) -> str:
    try:
        from docx import Document  # type: ignore
    except Exception as exc:  # pragma: no cover - environment guard
        raise SystemExit(
            "python-docx is required for the Word checks. "
            "Run with the M11 venv, for example "
            "/private/var/folders/6y/zmrd9pj92cg9nb02178y3v8w0000gn/T/opencode/m11venv/bin/python "
            "docs/tools/validate_m11_v141.py"
        ) from exc
    doc = Document(str(path))
    parts = [p.text for p in doc.paragraphs]
    for table in doc.tables:
        for row in table.rows:
            parts.extend(cell.text for cell in row.cells)
    return "\n".join(parts)


def table_by_header(doc, *headers: str, min_rows: int = 0):
    for table in doc.tables:
        if not table.rows:
            continue
        first = [c.text.strip() for c in table.rows[0].cells]
        if all(h in first for h in headers) and len(table.rows) >= min_rows:
            return table
    return None


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--report", type=Path, default=None, help="Write a Markdown report to this path")
    args = parser.parse_args()

    if not CSV_PATH.exists():
        print("FAIL missing " + str(CSV_PATH))
        return 1
    rows = load_csv()
    by_key = {r["technical_key"]: r for r in rows}
    columns = list(rows[0].keys()) if rows else []

    # ---------------------------------------------------------------- CSV shape
    check("CSV has 141 field rows", len(rows) == 141, f"found {len(rows)}")
    check("CSV has 28 columns", len(columns) == 28, f"found {len(columns)}")
    check("CSV has write_policy column", "write_policy" in columns)
    check("CSV has import_api_rule column", "import_api_rule" in columns)
    check("CSV technical keys are unique", len(by_key) == len(rows))
    check("CSV field numbers are unique", len({r["field_no"] for r in rows}) == len(rows))

    # ------------------------------------------------------- Point 9 item 1/2/3
    cv = by_key.get("common_version")
    if cv:
        params = load_json_params(cv)
        check("common_version lists VR-022", "VR-022" in cv["validation_rules"].split(";"), cv["validation_rules"])
        check(
            "common_version VR-022 scope is record+version",
            params.get("VR-022", {}).get("scope") == ["record", "version"],
            json.dumps(params.get("VR-022", {})),
        )
    else:
        check("common_version exists", False)

    pot = by_key.get("plan_objective_target")
    if pot:
        params = load_json_params(pot)
        check(
            "plan_objective_target VR-003 minimum is 0",
            params.get("VR-003", {}).get("min") == 0,
            json.dumps(params.get("VR-003", {})),
        )
    else:
        check("plan_objective_target exists", False)

    ccd = by_key.get("common_created_date")
    if ccd:
        params = load_json_params(ccd)
        check("common_created_date is datetime", ccd["data_type"] == "datetime", ccd["data_type"])
        check(
            "common_created_date VR-004 format includes time",
            params.get("VR-004", {}).get("format") == "Y-m-d H:i:s",
            json.dumps(params.get("VR-004", {})),
        )
    else:
        check("common_created_date exists", False)

    # ------------------------------------------------------------ attachments
    expected_mime = {
        "comp_evidence_attachment": [
            "application/pdf", "image/png", "image/jpeg",
        ],
        "qms_doc_attachment": [
            "application/pdf",
            "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
            "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
            "image/png", "image/jpeg",
        ],
        "aud_audit_report_attachment": [
            "application/pdf",
            "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
        ],
        "compenv_evidence_attachment": [
            "application/pdf", "image/png", "image/jpeg",
        ],
    }
    attachment_rows = {r["technical_key"]: r for r in rows if r["data_type"] == "attachment"}
    check(
        "attachment fields are exactly the documented four",
        set(attachment_rows) == set(expected_mime),
        ",".join(sorted(attachment_rows)),
    )
    for key, mimes in expected_mime.items():
        row = attachment_rows.get(key)
        if not row:
            check(f"attachment {key} exists", False)
            continue
        params = load_json_params(row).get("VR-010", {})
        check(f"{key} MIME list matches the policy", params.get("allowed_mime") == mimes, json.dumps(params.get("allowed_mime")))
        check(f"{key} max size is 20 MB", params.get("max_size_mb") == 20, str(params.get("max_size_mb")))
        check(f"{key} max files is 5", params.get("max_files") == 5, str(params.get("max_files")))

    # ------------------------------------------------------------------- JSON
    json_rows = {r["technical_key"]: r for r in rows if r["data_type"] == "json"}
    check("JSON fields are exactly the documented seven", len(json_rows) == 7, ",".join(sorted(json_rows)))
    try:
        import jsonschema  # type: ignore
    except Exception:
        jsonschema = None
    for key, row in sorted(json_rows.items()):
        params = load_json_params(row).get("VR-023", {})
        ref = params.get("schema_ref", "")
        path = DOCS / ref
        check(f"{key} has schema_ref", bool(ref), ref)
        check(f"{key} schema file exists", path.exists(), str(path))
        if not path.exists():
            continue
        try:
            schema = json.loads(path.read_text(encoding="utf-8"))
        except Exception as exc:
            check(f"{key} schema parses", False, str(exc))
            continue
        check(f"{key} schema parses", True)
        check(f"{key} schema is a top-level array", schema.get("type") == "array", str(schema.get("type")))
        check(f"{key} schema has required properties", bool(schema.get("items", {}).get("required")), "")
        check(
            f"{key} schema rejects unknown properties",
            schema.get("items", {}).get("additionalProperties") is False,
            str(schema.get("items", {}).get("additionalProperties")),
        )
        expected_schema_version = "1.1.0" if key in {"plan_risk_register", "plan_opportunity_register"} else "1.0.0"
        check(
            f"{key} schema version is {expected_schema_version}",
            params.get("schema_version") == expected_schema_version,
            str(params.get("schema_version")),
        )
        if jsonschema is not None:
            try:
                jsonschema.Draft202012Validator.check_schema(schema)
                check(f"{key} schema is valid JSON Schema 2020-12", True)
            except Exception as exc:
                check(f"{key} schema is valid JSON Schema 2020-12", False, str(exc)[:200])

    # ------------------------------------------------- combined JSON bundle
    bundle_path = DOCS / "M11_JSON_Schemas_v1.1.0.json"
    check("combined JSON bundle exists", bundle_path.exists(), str(bundle_path))
    if bundle_path.exists():
        try:
            bundle = json.loads(bundle_path.read_text(encoding="utf-8"))
            check("combined JSON bundle parses", True)
            check("combined JSON bundle version is 1.1.0", str(bundle.get("version")) == "1.1.0", str(bundle.get("version")))
            bundled = bundle.get("field_schemas", {})
            check("combined JSON bundle has all seven schemas", set(bundled) == set(json_rows), ",".join(sorted(bundled)))
            for key, row in sorted(json_rows.items()):
                schema = bundled.get(key)
                check(f"combined bundle contains {key}", schema is not None)
                if schema is None:
                    continue
                individual_path = DOCS / load_json_params(row).get("VR-023", {}).get("schema_ref", "")
                if individual_path.exists():
                    individual = json.loads(individual_path.read_text(encoding="utf-8"))
                    check(f"combined {key} matches its individual schema", schema == individual)
                if jsonschema is not None:
                    try:
                        jsonschema.Draft202012Validator.check_schema(schema)
                        check(f"combined {key} is valid JSON Schema 2020-12", True)
                    except Exception as exc:
                        check(f"combined {key} is valid JSON Schema 2020-12", False, str(exc)[:200])
        except Exception as exc:
            check("combined JSON bundle parses", False, str(exc)[:200])

    # ------------------------------------------------------- write policy rules
    system_only = {"common_created_by", "common_created_date"}
    workflow_only = {
        "common_status", "common_approved_by", "common_approval_date",
        "common_reviewed_by", "common_review_date",
    }
    for key in sorted(system_only):
        row = by_key.get(key)
        if not row:
            check(f"{key} exists for write policy", False)
            continue
        check(f"{key} write_policy is system_only", row["write_policy"] == "system_only", row["write_policy"])
        check(f"{key} edit_permission is system_only", row["edit_permission"] == "system_only", row["edit_permission"])
        check(f"{key} import/API ignores input", row["import_api_rule"] == "server_sets_ignore_input", row["import_api_rule"])
    for key in sorted(workflow_only):
        row = by_key.get(key)
        if not row:
            check(f"{key} exists for write policy", False)
            continue
        check(f"{key} write_policy is workflow_only", row["write_policy"] == "workflow_only", row["write_policy"])
        check(f"{key} edit_permission is workflow_only", row["edit_permission"] == "workflow_only", row["edit_permission"])
        check(f"{key} import/API is transition_only", row["import_api_rule"] == "transition_only", row["import_api_rule"])
    ordinary = [r for r in rows if r["technical_key"] not in system_only | workflow_only]
    check("all remaining fields are ordinary writes", all(r["write_policy"] == "ordinary" for r in ordinary), f"{len(ordinary)} fields")
    check(
        "all ordinary fields use admin_iso_records_manage",
        all(r["edit_permission"] == "admin_iso_records_manage" for r in ordinary),
        "",
    )
    check(
        "every row has a write_policy",
        all(r["write_policy"] in {"ordinary", "system_only", "workflow_only"} for r in rows),
        "",
    )
    check(
        "every row has an import_api_rule",
        all(r["import_api_rule"] in {"validate_as_user_input", "server_sets_ignore_input", "transition_only"} for r in rows),
        "",
    )

    # --------------------------------------------------------------- VR-027
    cab = by_key.get("common_approved_by")
    if cab:
        params = load_json_params(cab).get("VR-027", {})
        check(
            "VR-027 override_permission is admin_iso_records_override",
            params.get("override_permission") == "admin_iso_records_override",
            str(params.get("override_permission")),
        )
        check("VR-027 requires a reason", params.get("require_reason") is True, str(params.get("require_reason")))
        check("VR-027 reason length is at least 10", params.get("reason_min_length") == 10, str(params.get("reason_min_length")))
        check("VR-027 writes an audit entry", params.get("audit") is True, str(params.get("audit")))
    else:
        check("common_approved_by exists", False)

    # ----------------------------------------------------------- Greek coverage
    check("all CSV rows carry G1_full_required", all(r["greek_coverage"] == "G1_full_required" for r in rows))
    manifest = list(csv.DictReader(MANIFEST_PATH.open(encoding="utf-8-sig"))) if MANIFEST_PATH.exists() else []
    manifest_keys = {m["key"] for m in manifest}
    check("Greek manifest has 446 keys", len(manifest) == 446, f"found {len(manifest)}")
    check("Greek manifest keys are unique", len(manifest_keys) == len(manifest), f"found {len(manifest_keys)} unique")
    check(
        "Greek manifest has 12 translated content-library keys",
        sum(1 for m in manifest if m["namespace"] == "iso_content") == 12
        and all(m["el"].strip() for m in manifest if m["namespace"] == "iso_content"),
        str(sum(1 for m in manifest if m["namespace"] == "iso_content")),
    )
    check(
        "Greek manifest has no pending_client_decision status",
        all(
            m["status"] in {
                "required_before_M12", "not_required_reserved", "not_required_retired",
            }
            for m in manifest
        ),
    )
    check(
        "every required Greek manifest row is tied to G1",
        all(
            m["acceptance_gate"].startswith("G1") if m["status"] == "required_before_M12" else True
            for m in manifest
        ),
    )
    check(
        "manifest contains every CSV field label key",
        all(r["greek_key"] in manifest_keys for r in rows),
    )
    check(
        "manifest contains every CSV help key",
        all(r["help_key"] in manifest_keys for r in rows),
    )
    en_keys = php_keys(EN_LANG)
    el_keys = php_keys(EL_LANG)
    missing_el = sorted(set(en_keys) - set(el_keys))
    check("el/iso_content.php has every en key", not missing_el, ",".join(missing_el[:10]))
    required_point9_keys = [
        "reimport_preserving", "replace_customized", "replace_reason", "replace_confirm",
        "reimported_replaced", "changed_fields", "overlay_customizations", "conflicts",
        "missing_default_links", "links_added", "rolled_back_with_conflicts", "rollback_conflicts",
    ]
    check(
        "the 12 new el keys are present and non-empty",
        all(k in el_keys and el_keys[k].strip() for k in required_point9_keys),
        ",".join(k for k in required_point9_keys if k not in el_keys or not el_keys[k].strip()),
    )

    # -------------------------------------------------------------- YAML rules
    if YAML_PATH.exists():
        try:
            import yaml  # type: ignore
            ydata = yaml.safe_load(YAML_PATH.read_text(encoding="utf-8"))
            check("validation-rules v1.2.0 parses", isinstance(ydata, dict))
            check("validation-rules version is 1.3.1", str(ydata.get("version")) == "1.3.1", str(ydata.get("version")))
            rules = {r["rule_id"]: r for r in ydata.get("rules", [])}
            check(
                "YAML VR-027 default override is admin_iso_records_override",
                rules.get("VR-027", {}).get("parameters", {}).get("override_permission", {}).get("default")
                == "admin_iso_records_override",
            )
            policies = ydata.get("field_write_policies", {})
            check("YAML documents the seven field write policies", len(policies) == 7, str(len(policies)))
            check(
                "YAML marks common_created_date system_only",
                policies.get("common_created_date", {}).get("write_policy") == "system_only",
            )
            check(
                "YAML marks common_status workflow_only",
                policies.get("common_status", {}).get("write_policy") == "workflow_only",
            )
            inst = {i["field_key"]: i for i in ydata.get("field_instances", [])}
            check(
                "YAML common_created_date uses Y-m-d H:i:s",
                any(
                    rule.get("rule_id") == "VR-004" and rule.get("parameters", {}).get("format") == "Y-m-d H:i:s"
                    for rule in inst.get("common_created_date", {}).get("rules", [])
                ),
            )
        except Exception as exc:
            check("validation-rules v1.2.0 parses", False, str(exc)[:200])
    else:
        check("validation-rules.v1.3.1.yaml exists", False)

    # ------------------------------------------------------------- permissions
    if ROLES_PATH.exists():
        roles = ROLES_PATH.read_text(encoding="utf-8")
        check("roles matrix grants admin_iso_records_override to Admin", "admin_iso_records_override" in roles)
        check(
            "roles matrix restricts the override to Admin only",
            bool(re.search(r"override[^\n]*\|\s*Yes\s*\|\s*No\s*\|\s*No\s*\|\s*No\s*\|", roles, re.I)),
        )
        check("roles matrix states approve is not an override", "not an approval permission" in roles or "not an override permission" in roles or "only; holding it does not allow self-approval" in roles)
    else:
        check("roles-permissions.v1.2.0.md exists", False)

    # ----------------------------------------------------------------- Word
    if not DOCX_PATH.exists():
        check("Word specification v1.4 exists", False)
    else:
        check("Word specification v1.4 exists", True)
        try:
            from docx import Document  # type: ignore
            doc = Document(str(DOCX_PATH))
        except Exception as exc:
            check("Word specification opens", False, str(exc)[:200])
            doc = None
        if doc is not None:
            check("Word specification opens", True)
            core = doc.core_properties
            check("Word title says v1.4.2", "v1.4.2" in (core.title or ""), core.title or "")
            cover = table_by_header(doc, "Item", "Detail", min_rows=5)
            check(
                "Word cover states version 1.4.2",
                cover is not None and any("1.4.2" in r.cells[1].text for r in cover.rows),
            )
            revisions = table_by_header(doc, "Version", "Change", min_rows=5)
            check("Word has no internal revision-history table", revisions is None)
            text = docx_text(DOCX_PATH)
            check("Word omits the Point 9 response table", "Point 9 of the Client Review" not in text)
            check("Word omits the earlier review-response table", "Response to Client Review Points" not in text)
            check("Word omits the previous-clarification notes", "Previous Clarifications" not in text)
            check("Word omits the code-status section", "Current Code Status" not in text)
            check("Word has attachment policy 4.8", "4.8 Attachment policy" in text)
            check("Word has JSON schema section 4.9", "4.9 JSON schema definitions" in text)
            check("Word has Appendix C JSON appendix", "Appendix C - JSON Schema Definitions" in text)
            check("Word appendix names the combined JSON file", "M11_JSON_Schemas_v1.1.0.json" in text)
            check("Word appendix names all seven JSON fields", all(k in text for k in json_rows))
            check("Word has Greek coverage 7.5", "7.5 Greek coverage commitment" in text)
            check("Word has write policy 9.7", "9.7 Field write policies" in text)
            check("Word has override section 9.8", "9.8 Override permission" in text)
            check(
                "Word no longer sets greek_coverage to pending_client_decision",
                not re.search(r"greek_coverage\s*[:=]\s*pending_client_decision", text),
            )
            check(
                "Word states the G1 Greek commitment",
                "G1_full_required" in text or "G1 locked" in text or "G1 selected" in text or "selected G1" in text,
            )
            check("Word mentions admin_iso_records_override", "admin_iso_records_override" in text)

            # ---- Point 4: verification scope, 8.4, 12.4, AT-028, formatting ----
            check(
                "Word 1.6 states V1 and V2 were not performed",
                "V1 requirement-wording verification and V2 compliance verification have not been performed"
                in text,
            )
            check(
                "Word 1.6 keeps V0 as the only claim",
                "no V1 or V2 claim is made" in text and "Only V0 has been performed (126 fields)" in text,
            )
            verify_table = table_by_header(
                doc, "Level", "Name", "What is verified", "Status", min_rows=4
            )
            if verify_table is None:
                check("Word 1.6 verification-level table found", False)
            else:
                vstat = {
                    r.cells[0].text.strip(): r.cells[3].text.strip()
                    for r in verify_table.rows[1:]
                }
                check(
                    "Word 1.6 V0 status is structure only",
                    "structure only" in vstat.get("V0", ""),
                    vstat.get("V0", ""),
                )
                check(
                    "Word 1.6 V1 status says not performed",
                    "not performed" in vstat.get("V1", "").lower(),
                    vstat.get("V1", ""),
                )
                check(
                    "Word 1.6 V2 status says not performed",
                    "not performed" in vstat.get("V2", "").lower(),
                    vstat.get("V2", ""),
                )

            overlay = table_by_header(
                doc, "Overlay id", "Technical key (code)", "Items",
                "Department assignments", min_rows=4,
            )
            if overlay is None:
                check("Word 8.4 separates items from department assignments", False, "table not found")
            else:
                check("Word 8.4 separates items from department assignments", True)
                header = [c.text.strip() for c in overlay.rows[0].cells]
                check(
                    "Word 8.4 no longer labels item counts as assignments",
                    "Assign-ments" not in header,
                    str(header),
                )
                counts = {
                    r.cells[1].text.strip(): (r.cells[5].text.strip(), r.cells[6].text.strip())
                    for r in overlay.rows[1:]
                }
                check(
                    "Word 8.4 m8 has 2 items and 1 department assignment",
                    counts.get("m8-staging-test") == ("2 (flinkiso)", "1 (department)"),
                    str(counts.get("m8-staging-test")),
                )
                check(
                    "Word 8.4 default pack has 24 items and 0 assignments",
                    counts.get("default_iso_pack") == ("24 (library)", "0"),
                    str(counts.get("default_iso_pack")),
                )
                check(
                    "Word 8.4 empty draft has 0 items and 0 assignments",
                    counts.get("iso9001_2015_company") == ("0", "0"),
                    str(counts.get("iso9001_2015_company")),
                )

            at_table = table_by_header(
                doc, "Test", "Path", "Test steps", "Expected server proof", min_rows=7
            )
            if at_table is None:
                check("Word AT-028 acceptance-test table found", False, "table not found")
            else:
                at_paths = {r.cells[1].text.strip() for r in at_table.rows[1:]}
                required_paths = {
                    "Dynamic form", "CSV import", "XLSX import",
                    "JSON field payload", "REST API", "Workflow transition",
                }
                check(
                    "Word AT-028 covers all six M12 input paths",
                    required_paths <= at_paths,
                    str(sorted(at_paths)),
                )
            check(
                "Word AT-028 is mandatory and a release blocker",
                "AT-028 is a mandatory M12 acceptance test and a release blocker" in text,
            )
            check(
                "Word AT-028 proves server recalculation and mismatch rejection",
                "server recalculates" in text and "rejects any mismatch with VR-028" in text,
            )

            check(
                "Word 12.4 is one consolidated register",
                "12.4.1 Additional decisions" not in text,
            )
            decision_table = table_by_header(
                doc, "#", "Decision", "Options", "Recommended default", min_rows=15
            )
            if decision_table is None:
                check("Word 12.4 decision register found", False, "table not found")
            else:
                decision_ids = [r.cells[0].text.strip() for r in decision_table.rows[1:]]
                check(
                    "Word 12.4 register covers D1-D20",
                    decision_ids == [f"D{i}" for i in range(1, 21)],
                    str(decision_ids),
                )
                check(
                    "Word 12.4 every decision has clear A and B options",
                    all(
                        "A:" in r.cells[2].text and "B:" in r.cells[2].text
                        for r in decision_table.rows[1:]
                    ),
                )
                check(
                    "Word 12.4 every decision has a recommended default",
                    all(r.cells[3].text.strip() for r in decision_table.rows[1:]),
                )
                decided = [r.cells[1].text for r in decision_table.rows[1:]]
                check(
                    "Word 12.4 includes the 17 mappings and 141-field decisions",
                    any("17 clause-to-module" in d for d in decided)
                    and any("141-field" in d for d in decided),
                )

            from docx.oxml.ns import qn as _qn

            no_repeat, no_split, mixed_sizes = [], [], []
            for ti, table in enumerate(doc.tables):
                if len(table.rows) == 1 and len(table.columns) == 1:
                    continue
                trpr = table.rows[0]._tr.trPr
                if trpr is None or trpr.find(_qn("w:tblHeader")) is None:
                    no_repeat.append(ti)
                for row in table.rows:
                    rpr = row._tr.trPr
                    if rpr is None or rpr.find(_qn("w:cantSplit")) is None:
                        no_split.append(ti)
                        break
                sizes = set()
                for row in table.rows[1:]:
                    for cell in row.cells:
                        for para in cell.paragraphs:
                            for run in para.runs:
                                if run.font.size:
                                    sizes.add(round(run.font.size.pt, 1))
                if len(sizes) > 1:
                    mixed_sizes.append((ti, sorted(sizes)))
            check("Word every table header repeats across pages", not no_repeat, str(no_repeat))
            check("Word every table row is kept on one page", not no_split, str(no_split))
            check(
                "Word table body font is uniform per table",
                not mixed_sizes,
                str(mixed_sizes[:5]),
            )
            h1 = [p for p in doc.paragraphs if p.style.name == "Heading 1"]
            h2 = [p for p in doc.paragraphs if p.style.name == "Heading 2"]
            check(
                "Word Heading 1 starts a new page and keeps with next",
                bool(h1) and all(
                    p.paragraph_format.page_break_before and p.paragraph_format.keep_with_next
                    for p in h1
                ),
            )
            check(
                "Word Heading 2 keeps with next",
                bool(h2) and all(p.paragraph_format.keep_with_next for p in h2),
            )

            appendix = table_by_header(doc, "No", "Technical Key", min_rows=142)
            if appendix is None:
                check("Word Appendix B has 141 field rows", False, "table not found")
            else:
                word_keys = [r.cells[1].text.strip() for r in appendix.rows[1:] if r.cells[1].text.strip()]
                check("Word Appendix B has 141 field rows", len(word_keys) == 141, f"found {len(word_keys)}")
                check("Word Appendix B keys match the CSV", word_keys == [r["technical_key"] for r in rows])
                expected_rows = [
                    [
                        r["field_no"], r["technical_key"], r["label_en"], r["data_type"],
                        r["required_rule"], r["validation_rules"], r["clause_mapping"],
                        r["module"], r["lookup_source"], r["field_group"],
                    ]
                    for r in rows
                ]
                actual_rows = [[c.text.strip() for c in row.cells] for row in appendix.rows[1:]]
                check("Word Appendix B row values match the CSV", actual_rows == expected_rows)

            field_table = table_by_header(doc, "Field", "Parameters", min_rows=10)
            if field_table is None:
                check("Word 4.6 field table found", False)
            else:
                fr = {r.cells[0].text.strip(): [c.text.strip() for c in r.cells] for r in field_table.rows[1:]}
                check(
                    "Word common_version lists VR-022",
                    "VR-022" in fr.get("common_version", ["", "", ""])[2],
                    str(fr.get("common_version")),
                )
                check(
                    "Word plan_objective_target shows minimum 0",
                    "min 0" in " ".join(fr.get("plan_objective_target", [])).lower(),
                )
                check(
                    "Word common_created_date shows Y-m-d H:i:s",
                    "Y-m-d H:i:s" in " ".join(fr.get("common_created_date", [])),
                )

            att_table = table_by_header(doc, "Field", "Allowed file types", min_rows=4)
            if att_table is None:
                check("Word 4.8 attachment table found", False)
            else:
                check("Word 4.8 attachment table found", True)
                for r in att_table.rows[1:]:
                    key = r.cells[0].text.strip()
                    row = attachment_rows.get(key)
                    if not row:
                        check(f"Word attachment row {key} matches a CSV field", False)
                        continue
                    mimes = load_json_params(row).get("VR-010", {}).get("allowed_mime", [])
                    cell = r.cells[4].text
                    check(
                        f"Word attachment MIME row {key} matches CSV",
                        all(m in cell for m in mimes) and cell.count("application/") + cell.count("image/") >= len(mimes),
                    )

            json_table = table_by_header(doc, "Field", "Schema file", min_rows=7)
            if json_table is None:
                check("Word 4.9 JSON table found", False)
            else:
                check("Word 4.9 JSON table found", True)
                word_json = {r.cells[0].text.strip(): r.cells[1].text.strip() for r in json_table.rows[1:]}
                check("Word 4.9 lists all seven JSON fields", set(word_json) == set(json_rows))
                for key in json_rows:
                    check(
                        f"Word 4.9 path for {key} is docs/schemas/",
                        word_json.get(key, "").startswith("docs/schemas/"),
                        word_json.get(key, ""),
                    )

            app_c_tables = [t for t in doc.tables if len(t.rows) == 1 and len(t.columns) == 1 and t.rows[0].cells[0].text.lstrip().startswith("{")]
            if len(app_c_tables) == 7:
                try:
                    word_bundle = json.loads(bundle_path.read_text(encoding="utf-8"))
                    for key, table in zip(json_rows, app_c_tables):
                        try:
                            word_schema = json.loads(table.rows[0].cells[0].text)
                            check(
                                f"Word Appendix C {key} matches the combined JSON",
                                word_schema == word_bundle["field_schemas"].get(key),
                            )
                        except Exception as exc:
                            check(f"Word Appendix C {key} parses", False, str(exc)[:160])
                except Exception as exc:
                    check("Word Appendix C bundle parses", False, str(exc)[:160])
            else:
                check("Word Appendix C has seven schema tables", False, f"found {len(app_c_tables)}")

            policy_table = table_by_header(doc, "Field", "write_policy", min_rows=7)
            if policy_table is None:
                check("Word 9.7 write policy table found", False)
            else:
                check("Word 9.7 write policy table found", True)
                word_policies = {r.cells[0].text.strip(): r.cells[1].text.strip() for r in policy_table.rows[1:]}
                for key in system_only:
                    check(f"Word 9.7 {key} is system_only", word_policies.get(key) == "system_only", word_policies.get(key, ""))
                for key in workflow_only:
                    check(f"Word 9.7 {key} is workflow_only", word_policies.get(key) == "workflow_only", word_policies.get(key, ""))

            override_table = table_by_header(doc, "Permission", "Holder", min_rows=1)
            if override_table is None:
                check("Word 9.8 override table found", False)
            else:
                found = any(
                    r.cells[0].text.strip() == "admin_iso_records_override" and "Admin only" in r.cells[1].text
                    for r in override_table.rows[1:]
                )
                check("Word 9.8 grants the override to Admin only", found)

    # ------------------------------------------------------- delivery package
    delivery = ROOT.parents[1] / "M11_Delivery_v1.4.2"
    check("delivery folder exists", delivery.is_dir(), str(delivery))
    if delivery.is_dir():
        pairs = [
            ("M11_ISO_Catalog_Matrix_v1.4.2_Complete.docx", DOCX_PATH),
            ("M11_Field_Dictionary_v1.4.2.csv", CSV_PATH),
            ("M11_JSON_Schemas_v1.1.0.json", DOCS / "M11_JSON_Schemas_v1.1.0.json"),
            ("M11_Greek_Coverage_Manifest_v1.4.2.csv", MANIFEST_PATH),
            ("M11_v1.4.2_Client_Change_Summary.docx", DOCS / "M11_v1.4.2_Client_Change_Summary.docx"),
        ]
        for name, source in pairs:
            target = delivery / name
            check(f"delivery contains {name}", target.exists(), str(target))
            if target.exists() and source.exists() and source.is_file():
                check(f"delivery {name} matches the validated source", target.read_bytes() == source.read_bytes())
        check(
            "delivery folder has exactly five entries",
            len(list(delivery.iterdir())) == 5,
            str(sorted(p.name for p in delivery.iterdir())),
        )

    zip_path = ROOT.parents[1] / "M11_Delivery_v1.4.2.zip"
    check("delivery zip exists", zip_path.is_file(), str(zip_path))
    if zip_path.is_file():
        with zipfile.ZipFile(zip_path) as zf:
            zip_names = zf.namelist()
        zip_files = [n for n in zip_names if not n.endswith("/")]
        check(
            "delivery zip contains exactly five file entries",
            len(zip_files) == 5,
            str(zip_names),
        )
        check(
            "delivery zip has no directory entries",
            len(zip_files) == len(zip_names),
            str(zip_names),
        )
        check(
            "delivery zip keeps the M11_Delivery folder",
            all(n.startswith("M11_Delivery_v1.4.2/") for n in zip_files),
            str(zip_names),
        )

    # The client-facing copy under finalM11Client must be identical to the build.
    client_folder = ROOT.parents[1] / "finalM11Client" / "M11_Delivery_v1.4.2"
    client_zip = ROOT.parents[1] / "finalM11Client" / "M11_Delivery_v1.4.2.zip"
    check("finalM11Client delivery folder exists", client_folder.is_dir(), str(client_folder))
    if client_folder.is_dir() and delivery.is_dir():
        for source in sorted(delivery.iterdir()):
            target = client_folder / source.name
            check(
                f"finalM11Client delivery contains {source.name}",
                target.is_file() and target.read_bytes() == source.read_bytes(),
                str(target),
            )
    check(
        "finalM11Client delivery zip matches the root delivery zip",
        client_zip.is_file() and zip_path.is_file() and client_zip.read_bytes() == zip_path.read_bytes(),
        str(client_zip),
    )

    # ---------------------------------------------------- v1.4.2 client corrections
    # CSV VR-028 on both registers
    prr = by_key.get("plan_risk_register")
    por = by_key.get("plan_opportunity_register")
    if prr:
        check("plan_risk_register lists VR-028", "VR-028" in prr["validation_rules"].split(";"), prr["validation_rules"])
        p = load_json_params(prr).get("VR-028", {})
        check("plan_risk_register VR-028 on_mismatch is reject", p.get("on_mismatch") == "reject", str(p.get("on_mismatch")))
        check("plan_risk_register VR-028 server_recalculates", p.get("server_recalculates") is True, str(p.get("server_recalculates")))
        check("plan_risk_register VR-028 paths include all six", set(p.get("input_paths", [])) == {"form", "csv", "xlsx", "json", "api", "workflow"}, str(p.get("input_paths")))
    else:
        check("plan_risk_register exists", False)
    if por:
        check("plan_opportunity_register lists VR-028", "VR-028" in por["validation_rules"].split(";"), por["validation_rules"])
        p = load_json_params(por).get("VR-028", {})
        check("plan_opportunity_register VR-028 on_mismatch is reject", p.get("on_mismatch") == "reject", str(p.get("on_mismatch")))
        check("plan_opportunity_register VR-028 paths include all six", set(p.get("input_paths", [])) == {"form", "csv", "xlsx", "json", "api", "workflow"}, str(p.get("input_paths")))
    else:
        check("plan_opportunity_register exists", False)
    eas = by_key.get("env_aspect_significance_score")
    if eas:
        check("env_aspect_significance_score notes state it is not calculated", "not a calculated field" in (eas.get("notes") or ""), eas.get("notes", "")[:80])

    # manifest status counts
    check("Greek manifest required_before_M12 count is 435", sum(1 for m in manifest if m["status"] == "required_before_M12") == 435)
    check("Greek manifest translated count is 12", sum(1 for m in manifest if m["status"] == "required_before_M12" and m["el"].strip()) == 12)
    check("Greek manifest outstanding count is 423", sum(1 for m in manifest if m["status"] == "required_before_M12" and not m["el"].strip()) == 423)
    check("Greek manifest retired count is 6", sum(1 for m in manifest if m["status"] == "not_required_retired") == 6)
    check("Greek manifest reserved count is 5", sum(1 for m in manifest if m["status"] == "not_required_reserved") == 5)

    # YAML v1.3.1
    if YAML_PATH.exists():
        try:
            import yaml as _y
            yd = _y.safe_load(YAML_PATH.read_text(encoding="utf-8"))
            rules = {r["rule_id"]: r for r in yd.get("rules", [])}
            check("YAML defines VR-028", "VR-028" in rules, "VR-028" if "VR-028" in rules else "missing")
            if "VR-028" in rules:
                check("YAML VR-028 type is calculated_value", rules["VR-028"].get("type") == "calculated_value", str(rules["VR-028"].get("type")))
            inst = {i["field_key"]: i for i in yd.get("field_instances", [])}
            check("YAML has plan_risk_register instance", "plan_risk_register" in inst)
            check("YAML has plan_opportunity_register instance", "plan_opportunity_register" in inst)
            calc = yd.get("calculated_fields", {})
            check("YAML calculated_fields has both registers", set(calc.keys()) == {"plan_risk_register", "plan_opportunity_register"}, ",".join(calc.keys()))
            check("YAML enforcement_paths has six", set(yd.get("enforcement_paths", [])) == {"form", "csv", "xlsx", "json", "api", "workflow"}, str(yd.get("enforcement_paths")))
        except Exception as exc:
            check("YAML v1.3.1 extended checks", False, str(exc)[:200])

    # schemas
    risk_schema = json.loads((DOCS / "schemas" / "plan_risk_register.json").read_text(encoding="utf-8"))
    check("risk schema $id is 1.1.0", "1.1.0" in risk_schema.get("$id", ""), risk_schema.get("$id", ""))
    check("risk schema has allOf band constraints", isinstance(risk_schema.get("items", {}).get("allOf"), list) and len(risk_schema["items"]["allOf"]) == 4, str(len(risk_schema.get("items", {}).get("allOf", []))))
    opp_schema = json.loads((DOCS / "schemas" / "plan_opportunity_register.json").read_text(encoding="utf-8"))
    check("opportunity schema $id is 1.1.0", "1.1.0" in opp_schema.get("$id", ""), opp_schema.get("$id", ""))

    # Word checks
    if doc is not None:
        footer_texts = [sec.footer.paragraphs[0].text for sec in doc.sections]
        check("Word footers carry v1.4.2", all("v1.4.2" in ft for ft in footer_texts), " | ".join(footer_texts))
        check("Word second footer says Appendices", "Appendices" in footer_texts[1], footer_texts[1])
        text = docx_text(DOCX_PATH)
        check("Word has 4.10 section", "4.10 Calculated risk-score relationships" in text)
        check("Word has Appendix D", "Appendix D - Greek Coverage Manifest" in text)
        check("Word has Appendix D table with 446 manifest rows", any(t.rows and t.rows[0].cells[0].text.strip()=="Key" and len(t.rows)==447 for t in doc.tables))
        check("Word omits superseded Greek wording (kept where they already exist)", "kept where they already exist" not in text)
        check("Word omits superseded Greek wording (fall back to English until supplied)", "fall back to English until Greek translations are supplied" not in text)
        check("Word Section 8 names https://dctrd.us/", "https://dctrd.us/" in text)
        check("Word Section 8 names database LmS-YrR-biZ1", "LmS-YrR-biZ1" in text)
        check("Word Section 8 has no second-root caveat", "second Laravel application root" not in text)
        check("Word has VR-028 rule row", "VR-028" in text and "calculated_value" in text)
        check("Word has VR-028 path matrix", "Dynamic form" in text and "REST API" in text)
        check("Word P34 corrected footer disclaimer claim", "V0 structure-verified only" in text)
        # Greek manifest status in Word
        check("Word states 423 outstanding Greek keys", "423 are outstanding" in text or "423 outstanding" in text)
        check("Word states 12 translated Greek keys", "12 are already translated" in text or "12 translated" in text)

    # ------------------------------------------------------- delivery package
    delivery = ROOT.parents[1] / "M11_Delivery_v1.4.2"
    check("delivery folder exists", delivery.is_dir(), str(delivery))
    if delivery.is_dir():
        pairs = [
            ("M11_ISO_Catalog_Matrix_v1.4.2_Complete.docx", DOCX_PATH),
            ("M11_Field_Dictionary_v1.4.2.csv", CSV_PATH),
            ("M11_JSON_Schemas_v1.1.0.json", DOCS / "M11_JSON_Schemas_v1.1.0.json"),
            ("M11_Greek_Coverage_Manifest_v1.4.2.csv", MANIFEST_PATH),
            ("M11_v1.4.2_Client_Change_Summary.docx", DOCS / "M11_v1.4.2_Client_Change_Summary.docx"),
        ]
        for name, source in pairs:
            target = delivery / name
            check(f"delivery contains {name}", target.exists(), str(target))
            if target.exists() and source.exists() and source.is_file():
                check(f"delivery {name} matches the validated source", target.read_bytes() == source.read_bytes())
        check("delivery contains exactly five files", len(list(delivery.iterdir())) == 5, str(len(list(delivery.iterdir()))))

    # ---------------------------------------------------- v1.4.2 client corrections
    prr = by_key.get("plan_risk_register")
    por = by_key.get("plan_opportunity_register")
    if prr:
        check("plan_risk_register lists VR-028", "VR-028" in prr["validation_rules"].split(";"), prr["validation_rules"])
        p = load_json_params(prr).get("VR-028", {})
        check("plan_risk_register VR-028 on_mismatch is reject", p.get("on_mismatch") == "reject", str(p.get("on_mismatch")))
        check("plan_risk_register VR-028 server_recalculates", p.get("server_recalculates") is True, str(p.get("server_recalculates")))
        check("plan_risk_register VR-028 paths include all six", set(p.get("input_paths", [])) == {"form", "csv", "xlsx", "json", "api", "workflow"}, str(p.get("input_paths")))
    else:
        check("plan_risk_register exists", False)
    if por:
        check("plan_opportunity_register lists VR-028", "VR-028" in por["validation_rules"].split(";"), por["validation_rules"])
        p = load_json_params(por).get("VR-028", {})
        check("plan_opportunity_register VR-028 on_mismatch is reject", p.get("on_mismatch") == "reject", str(p.get("on_mismatch")))
        check("plan_opportunity_register VR-028 paths include all six", set(p.get("input_paths", [])) == {"form", "csv", "xlsx", "json", "api", "workflow"}, str(p.get("input_paths")))
    else:
        check("plan_opportunity_register exists", False)
    eas = by_key.get("env_aspect_significance_score")
    if eas:
        check("env_aspect_significance_score notes state it is not calculated", "not a calculated field" in (eas.get("notes") or ""), (eas.get("notes") or "")[:80])

    check("Greek manifest required_before_M12 count is 435", sum(1 for m in manifest if m["status"] == "required_before_M12") == 435)
    check("Greek manifest translated count is 12", sum(1 for m in manifest if m["status"] == "required_before_M12" and m["el"].strip()) == 12)
    check("Greek manifest outstanding count is 423", sum(1 for m in manifest if m["status"] == "required_before_M12" and not m["el"].strip()) == 423)
    check("Greek manifest retired count is 6", sum(1 for m in manifest if m["status"] == "not_required_retired") == 6)
    check("Greek manifest reserved count is 5", sum(1 for m in manifest if m["status"] == "not_required_reserved") == 5)

    if YAML_PATH.exists():
        try:
            import yaml as _y
            yd = _y.safe_load(YAML_PATH.read_text(encoding="utf-8"))
            rules = {r["rule_id"]: r for r in yd.get("rules", [])}
            check("YAML defines VR-028", "VR-028" in rules)
            if "VR-028" in rules:
                check("YAML VR-028 type is calculated_value", rules["VR-028"].get("type") == "calculated_value", str(rules["VR-028"].get("type")))
            inst = {i["field_key"]: i for i in yd.get("field_instances", [])}
            check("YAML has plan_risk_register instance", "plan_risk_register" in inst)
            check("YAML has plan_opportunity_register instance", "plan_opportunity_register" in inst)
            calc = yd.get("calculated_fields", {})
            check("YAML calculated_fields has both registers", set(calc.keys()) == {"plan_risk_register", "plan_opportunity_register"}, ",".join(calc.keys()))
            check("YAML enforcement_paths has six", set(yd.get("enforcement_paths", [])) == {"form", "csv", "xlsx", "json", "api", "workflow"}, str(yd.get("enforcement_paths")))
        except Exception as exc:
            check("YAML v1.3.1 extended checks", False, str(exc)[:200])

    risk_schema = json.loads((DOCS / "schemas" / "plan_risk_register.json").read_text(encoding="utf-8"))
    check("risk schema $id is 1.1.0", "1.1.0" in risk_schema.get("$id", ""), risk_schema.get("$id", ""))
    check("risk schema has allOf band constraints", isinstance(risk_schema.get("items", {}).get("allOf"), list) and len(risk_schema["items"]["allOf"]) == 4, str(len(risk_schema.get("items", {}).get("allOf", []))))
    opp_schema = json.loads((DOCS / "schemas" / "plan_opportunity_register.json").read_text(encoding="utf-8"))
    check("opportunity schema $id is 1.1.0", "1.1.0" in opp_schema.get("$id", ""), opp_schema.get("$id", ""))

    if doc is not None:
        footer_texts = [sec.footer.paragraphs[0].text for sec in doc.sections]
        check("Word footers carry v1.4.2", all("v1.4.2" in ft for ft in footer_texts), " | ".join(footer_texts))
        check("Word second footer says Appendices", "Appendices" in footer_texts[1], footer_texts[1])
        text = docx_text(DOCX_PATH)
        check("Word has 4.10 section", "4.10 Calculated risk-score relationships" in text)
        check("Word has Appendix D", "Appendix D - Greek Coverage Manifest" in text)
        check("Word has Appendix D table with 446 manifest rows", any(t.rows and t.rows[0].cells[0].text.strip()=="Key" and len(t.rows)==447 for t in doc.tables))
        check("Word omits superseded Greek wording (kept where they already exist)", "kept where they already exist" not in text)
        check("Word omits superseded Greek wording (fall back to English until supplied)", "fall back to English until Greek translations are supplied" not in text)
        check("Word Section 8 names https://dctrd.us/", "https://dctrd.us/" in text)
        check("Word Section 8 names database LmS-YrR-biZ1", "LmS-YrR-biZ1" in text)
        check("Word Section 8 has no second-root caveat", "second Laravel application root" not in text)
        check("Word has VR-028 rule row", "VR-028" in text and "calculated_value" in text)
        check("Word has VR-028 path matrix", "Dynamic form" in text and "REST API" in text)
        check("Word states 423 outstanding Greek keys", "423 are outstanding" in text or "423 outstanding" in text)
        check("Word states 12 translated Greek keys", "12 are already translated" in text or "12 translated" in text)

    # ------------------------------------------- v1.4.2 reconciliation checks
    if doc is not None:
        from docx.oxml.ns import qn as _qn

        text = docx_text(DOCX_PATH)

        # Table geometry: every table must fit the text width of its section.
        usable_twips = [
            int((s.page_width - s.left_margin - s.right_margin) / 635) for s in doc.sections
        ]
        over, section_index, table_index = [], 0, 0
        for child in doc.element.body.iterchildren():
            if child.tag == _qn("w:p"):
                ppr = child.find(_qn("w:pPr"))
                if ppr is not None and ppr.find(_qn("w:sectPr")) is not None:
                    section_index = min(section_index + 1, len(usable_twips) - 1)
            elif child.tag == _qn("w:tbl"):
                table = doc.tables[table_index]
                widths = []
                for cell in table.rows[0].cells:
                    tcw = cell._tc.tcPr.tcW if cell._tc.tcPr is not None else None
                    widths.append(int(tcw.get(_qn("w:w"))) if tcw is not None else 0)
                if sum(widths) > usable_twips[section_index] + 10:
                    over.append((table_index, sum(widths), usable_twips[section_index]))
                table_index += 1
        check("Word every table fits its section text width", not over, str(over))

        # AT-028 acceptance criteria must match the implemented batch and JSON rules.
        at = table_by_header(doc, "Test", "Path", "Test steps", "Expected server proof", min_rows=7)
        if at is None:
            check("Word AT-028 table found for reconciliation", False)
        else:
            at_rows = {r.cells[0].text.strip(): " ".join(c.text for c in r.cells) for r in at.rows[1:]}
            r02 = at_rows.get("AT-028-02", "")
            r03 = at_rows.get("AT-028-03", "")
            r04 = at_rows.get("AT-028-04", "")
            check(
                "AT-028-02 rejects the >10% batch with 0 rows persisted",
                (">10%" in r02 or "above 10%" in r02)
                and "whole batch" in r02
                and "0 rows persisted" in r02,
                r02[:160],
            )
            check(
                "AT-028-02 proves the exactly-10% partial-persist branch",
                "10%" in r02 and "9 valid rows" in r02,
                r02[:160],
            )
            check(
                "AT-028-03 repeats both batch branches through XLSX",
                "both AT-028-02" in r03 and "0 rows" in r03 and "9 valid rows" in r03,
                r03[:160],
            )
            check(
                "AT-028-04 rejects the whole record write for embedded JSON",
                "whole record write" in r04 and "no item is persisted" in r04,
                r04[:160],
            )
        check(
            "Word names JSON file import as a separate batch path",
            "JSON file import" in text
            and "array of objects keyed by technical_key" in text
            and "same importer and batch rule as CSV and XLSX" in text,
        )
        check(
            "Word has the 4.10.2 batch and JSON policy",
            "4.10.2 Batch and JSON import policy" in text,
        )
        check(
            "Word batch rule is strictly greater than 10%",
            "greater than 10%" in text and "Exactly 10%" in text,
        )
        check(
            "Word embedded JSON payload is atomic",
            "embedded JSON field payload" in text and "atomic" in text,
        )

        # D1-D20 sign-off record.
        dt = table_by_header(
            doc, "#", "Decision", "Options", "Recommended default", min_rows=15
        )
        if dt is None:
            check("Word D1-D20 register found for sign-off check", False)
        else:
            headers = [c.text.strip() for c in dt.rows[0].cells]
            ids = [r.cells[0].text.strip() for r in dt.rows[1:]]
            check("D1-D20 register has 20 decision rows", ids == [f"D{i}" for i in range(1, 21)], str(ids))
            check(
                "D1-D20 register has a Recorded choice column",
                any("Recorded choice" in h for h in headers),
                str(headers),
            )
            check(
                "every D1-D20 row has an empty recorded-choice cell",
                all(r.cells[4].text.strip() == "" for r in dt.rows[1:]),
                str([r.cells[4].text for r in dt.rows[1:]][:5]),
            )
        check(
            "12.6 sign-off requires the D1-D20 decision record",
            "D1-D20 decision record complete" in text,
        )
        check(
            "12.4 states a blank decision blocks sign-off",
            "A blank cell is an unrecorded decision and blocks sign-off" in text,
        )
        check(
            "12.6 states a signature with a blank D row is invalid",
            "A signature on a package with a blank D row is not a valid freeze" in text,
        )

        # Manifest count arithmetic.
        namespaces = Counter(m["namespace"] for m in manifest)
        check(
            "manifest namespace counts sum to 446",
            sum(namespaces.values()) == 446,
            str(dict(namespaces)),
        )
        lookups = [m for m in manifest if m["namespace"] == "flinkiso.lookups"]
        check(
            "manifest lookup block is 83 rows: 78 active + 5 retired",
            len(lookups) == 83
            and sum(1 for m in lookups if m["status"] == "required_before_M12") == 78
            and sum(1 for m in lookups if m["status"] == "not_required_retired") == 5,
            str(len(lookups)),
        )

        # Greek VR-028 key.
        vr_rows = [m for m in manifest if m["key"] == "flinkiso.validation.calculated_value"]
        check("Greek manifest contains the VR-028 message key", len(vr_rows) == 1, str(len(vr_rows)))
        if vr_rows:
            check(
                "VR-028 Greek key is required before M12",
                vr_rows[0]["status"] == "required_before_M12",
                vr_rows[0]["status"],
            )
            check(
                "VR-028 Greek key is explicitly outstanding",
                vr_rows[0]["el"].strip() == "",
                repr(vr_rows[0]["el"]),
            )
        check(
            "Word names the Greek VR-028 message key",
            "flinkiso.validation.calculated_value" in text,
        )

        # CSV and YAML policies.
        for key in ("plan_risk_register", "plan_opportunity_register"):
            row = by_key.get(key)
            if not row:
                check(f"{key} exists for batch policy", False)
                continue
            params = load_json_params(row).get("VR-028", {})
            batch = params.get("batch_rule", {})
            payload = params.get("json_payload_policy", {})
            check(
                f"{key} VR-028 batch threshold is 0.10 and strictly more_than",
                batch.get("threshold") == 0.10 and batch.get("comparison") == "more_than",
                str(batch),
            )
            check(
                f"{key} VR-028 JSON payload is atomic",
                payload.get("embedded_register") == "atomic_reject_whole_record",
                str(payload),
            )
            check(
                f"{key} VR-028 JSON file import uses the batch rule",
                payload.get("json_file_import") == "batch_rule",
                str(payload),
            )
        if YAML_PATH.exists():
            try:
                import yaml as _y
                yd = _y.safe_load(YAML_PATH.read_text(encoding="utf-8"))
                pol = yd.get("vr_028_policy", {})
                check(
                    "YAML records the VR-028 batch rule",
                    pol.get("batch_rule", {}).get("threshold") == 0.10
                    and pol.get("batch_rule", {}).get("comparison") == "more_than",
                    str(pol.get("batch_rule")),
                )
                check(
                    "YAML records atomic embedded JSON",
                    pol.get("json_payload_policy", {}).get("embedded_register") == "atomic_reject_whole_record",
                    str(pol.get("json_payload_policy")),
                )
                check(
                    "YAML records the Greek VR-028 key",
                    pol.get("greek_message_key") == "flinkiso.validation.calculated_value",
                    str(pol.get("greek_message_key")),
                )
            except Exception as exc:
                check("YAML vr_028_policy checks", False, str(exc)[:200])

    # ---------------------------------------------------------------- summary
    passed = sum(1 for ok, _, _ in RESULTS if ok)
    failed = len(RESULTS) - passed
    print()
    print(f"PASS {passed}  FAIL {failed}  TOTAL {len(RESULTS)}")
    if failed:
        print("Failed checks:")
        for ok, name, detail in RESULTS:
            if not ok:
                print("  - " + name + ((" — " + detail) if detail else ""))

    if args.report:
        args.report.parent.mkdir(parents=True, exist_ok=True)
        lines = [
            "# M11 v1.4.2 Validation Report",
            "",
            "**Date:** 7 December 2026",
            f"**Result:** PASS {passed} / FAIL {failed} / TOTAL {len(RESULTS)}",
            "",
            "| Result | Check | Detail |",
            "|---|---|---|",
        ]
        for ok, name, detail in RESULTS:
            safe_detail = detail.replace("|", "\\|")
            lines.append(f"| {'PASS' if ok else 'FAIL'} | {name} | {safe_detail} |")
        args.report.write_text("\n".join(lines) + "\n", encoding="utf-8")
        print("wrote report", args.report)

    return 0 if failed == 0 else 1


if __name__ == "__main__":
    sys.exit(main())
