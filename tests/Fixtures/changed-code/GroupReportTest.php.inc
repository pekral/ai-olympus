<?php
class GroupReportTest {
    public function check(Records $records): array { return $records->byGroup(1, []); }
}
