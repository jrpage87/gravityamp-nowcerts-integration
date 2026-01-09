# Implementation Plan - Workgroup Assignment

Supporting task assignment to NowCerts Workgroups when an individual producer is not selected.

## User Review Required

> [!IMPORTANT]
> I have assumed the API parameter for assigning a workgroup is `workgroup_name`. If your NowCerts API documentation specifies a different key (e.g., `group_id` or `workgroup_id`), please let me know.

## Proposed Changes

### [Component] UI / Settings
Add the ability to map a form field to the NowCerts Workgroup.

#### [MODIFY] [class-gravityamp-addon.php](file:///c:/Users/John%20Page/.gemini/antigravity/scratch/gravityamp-connector/includes/class-gravityamp-addon.php)
- Add `workgroup_mapping_text` textarea to `form_settings_fields`.
  - Label: "Workgroup ID Mapping".
  - Description: "Enter [Workgroup Name] | [Workgroup ID] per line."

### [Component] Entry Processing
Implement the logic to resolve Workgroup IDs from names.

#### [MODIFY] [class-gravity-handler.php](file:///c:/Users/John%20Page/.gemini/antigravity/scratch/gravityamp-connector/includes/class-gravity-handler.php)
- Update `handle_submission` and `process_move`:
  - When a workgroup name is retrieved from the entry:
  - Parse the new `workgroup_mapping_text` setting.
  - If a match is found for the name, use the corresponding ID.
  - Send both `work_group_name` and `work_group_id` if available.
- Update `process_move`:
  - Ensure workgroup/agent info is preserved or updated if needed (though current requirements focus on submission).

### [Component] API Layer
Ensure the API methods gracefully handle the new fields.

#### [MODIFY] [class-nowcerts-api.php](file:///c:/Users/John%20Page/.gemini/antigravity/scratch/gravityamp-connector/includes/class-nowcerts-api.php)
- Ensure `update_task_status` payload logic supports workgroup parameters if they are passed in the `$extra` array. (Currently it generic-merges `$extra`, so this should work without code changes if we pass the right keys).

## Verification Plan

### Manual Verification
1. **Producer Assignment**:
   - Submit a form with a Producer selected.
   - Verify in NowCerts (or logs) that the task is assigned to that individual (`assigned_to`).
2. **Workgroup Assignment**:
   - Submit a form with Producer EMPTY and a Workgroup selected.
   - Verify in NowCerts (or logs) that the task is assigned to the workgroup (`workgroup_name`).
3. **Logs Verification**:
   - Use the "View Sync Logs" button to confirm the payload being sent to NowCerts during submission.
