<details>
<summary><strong>Actionable comments (5)</strong></summary>
<dl>
<dd>
<br>

🔴 **(bug):** An invitation link can be used more than once · <code>app/Http/Controllers/InvitationAcceptController.php&#58;22</code>
The controller finds the invitation by token and never marks it accepted, so a forwarded link adds another member.
**How to fix:** accept only an invitation that is not accepted yet, and mark it accepted in the same step.
**Fix in this PR:** The fix is quick and no follow-up task is proposed.

🔴 **(bug):** An expired invitation still lets the colleague in · <code>app/Http/Controllers/InvitationAcceptController.php&#58;22</code>
<code>expires&#95;at</code> is written but never read, so a link older than 7 days still adds a member (issue #593, *The rules*).
**How to fix:** accept only an invitation whose expiry is still in the future.
**Fix in this PR:** The fix is quick and no follow-up task is proposed.

🟡 **(bug):** The daily invitation limit has its own counter · <code>app/Http/Controllers/Workspace/InvitationController.php&#58;27</code>
<code>app/Support/RateLimit/DailyQuota.php&#58;12</code> already counts a per-user daily quota, and the API entry point skips the new counter.
**How to fix:** use the existing daily quota in both entry points, with a limit of 20 invitations per owner a day.
**Fix in this PR:** The fix is quick and no follow-up task is proposed.

🟡 **(bug):** No test covers a cancelled invitation · <code>app/Models/Invitation.php&#58;999</code>
No test opens the link of a cancelled invitation.
**How to fix:** add a feature test that cancels an invitation and then opens its link.
**Fix in this PR:** @octocat please fix this in this PR, the fix is quick and no follow-up task is proposed.

🟡 **(refactor):** The daily count is computed twice
The API controller counts the daily invitations a second time.
**How to fix:** Use the existing implementation in <code>app/Support/RateLimit/DailyQuota.php&#58;12</code> instead of repeating the logic.
**Fix in this PR:** @octocat please fix this in this PR, the fix is quick and no follow-up task is proposed.

</dd>
</dl>
</details>