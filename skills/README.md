# Skills for the AI agent

This directory holds skills for the AI agent plugin
([tool_aiagent](https://lmscloud.io/products/ai-agent)). A skill is a set of instructions that the agent
loads when a task needs it, together with the web service functions the task uses.

Mini app does not need the AI agent, and nothing reads this directory when the AI agent is not installed.
When it is, the agent adds these skills to its list of skills and updates them when Mini app is upgraded,
unless an administrator has changed them.

Each file is one skill, named after its short name, in the format the AI agent's skill export writes, so a
file can also be imported by hand.

Teachers without the AI agent download a skill for any AI assistant from the activity form. Its template is
mod_miniapp_building.md, where the installed backends and their instructions are added. The assistant cannot
change the activity, so it writes the fields for the teacher to paste into the form; otherwise the two skills say
the same, and a change to one usually belongs in the other. Their sections on talking to the backend must be the same
text without the Markdown, which tests/skill_test.php checks.
