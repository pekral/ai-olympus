<?php
function untouchedAccess(Subject $subject): void { (new ReflectionMethod($subject, 'hidden'))->invoke($subject); }
