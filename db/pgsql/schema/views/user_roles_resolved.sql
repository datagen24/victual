-- ADR-0057 decision 4. Keep direct assignments in user_roles so that editing
-- them cannot turn a role inherited through a group into a permanent grant.
CREATE OR REPLACE VIEW user_roles_resolved AS
SELECT user_id, role_id FROM user_roles
UNION
SELECT gm.user_id, gr.role_id FROM group_members gm JOIN group_roles gr USING (group_id);
GRANT SELECT ON user_roles_resolved TO {{role:auth_owner}};
