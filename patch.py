import re

with open('crm/modules/purchase/dashboard_data.php', 'r') as f:
    content = f.read()

# Add cashFlowRows to the return array - replace the monthlyRows line
old = \"        'monthlyRows'  => \$monthlyRows,\\n    ];\"\nnew = \"        'monthlyRows'  => \$monthlyRows,\\n        'cashFlowRows' => \$cashFlowRows,\\n    ]\"\ncontent = content.replace(old, new)

with open('crm/modules/purchase/dashboard_data.php', 'w') as f:
    f.write(content)

print("Patched successfully")