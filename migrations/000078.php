<?php

// Every scheduled job ran twice in the Docker image, which recorded the weekly
// cost twice. Keep the later record of each day.

$db->exec('DELETE FROM total_yearly_cost WHERE rowid NOT IN (
               SELECT MAX(rowid) FROM total_yearly_cost GROUP BY user_id, date)');

?>
