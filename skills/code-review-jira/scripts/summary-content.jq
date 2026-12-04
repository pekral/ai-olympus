# Remove only a publisher-added mediaSingle and its matching caption inside a finding item.
def publisher_caption($label):
  {type:"paragraph",content:[{type:"text",text:$label}]} as $plain
  | . == $plain or . == ($plain | .content[0].marks = [{type:"strong"}]);

# Jira enriches a stored mention with the display name and the access level, so a mention compares by its account ID only.
def bare_mentions:
  walk(if type == "object" and .type? == "mention" then {type: "mention", attrs: {id: .attrs.id}} else . end);

def summary_content:
  bare_mentions | walk(if type == "object" and .type == "listItem" then
    .content |= reduce .[] as $node ([];
      if $node.type == "mediaSingle" and $node.content[0].type == "media"
         and (.[-1] | publisher_caption($node.content[0].attrs.alt))
      then .[:-1] else . + [$node] end)
  else . end);
