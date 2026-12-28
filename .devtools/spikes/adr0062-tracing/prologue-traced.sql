SELECT set_config('victual.request_id', $1, true) AS request_id,
       set_config('application_name', $2, true) AS application_name,
       set_config('victual.trace', 'on', true) AS trace,
       CASE WHEN $3::boolean AND NOT EXISTS (
                SELECT 1
                FROM unnest(ARRAY['auto_explain.log_min_duration',
                                  'auto_explain.log_nested_statements',
                                  'auto_explain.log_format']
                            || CASE WHEN current_setting('server_version_num')::int >= 160000
                                    THEN ARRAY['auto_explain.log_parameter_max_length']
                                    ELSE ARRAY[]::text[] END) AS required(name)
                WHERE NOT EXISTS (SELECT 1 FROM pg_catalog.pg_settings s WHERE s.name = required.name)
                   OR NOT has_parameter_privilege(current_user, required.name, 'SET'))
            THEN set_config('auto_explain.log_min_duration', '0', true) IS NOT NULL
             AND set_config('auto_explain.log_nested_statements', 'on', true) IS NOT NULL
             AND set_config('auto_explain.log_format', 'json', true) IS NOT NULL
             AND (current_setting('server_version_num')::int < 160000
                  OR set_config('auto_explain.log_parameter_max_length', '0', true) IS NOT NULL)
            ELSE false
       END AS plan_capture
